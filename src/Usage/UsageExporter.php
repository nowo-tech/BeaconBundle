<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nowo\BeaconBundle\Client\ClientUserAgent;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Envelope\ExplicitTlsHttpClient;
use Nowo\BeaconBundle\Ingest\IngestPaths;
use Nowo\BeaconBundle\Metrics\FirstFlushDelay;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Metrics\PeriodicExporterInterface;
use Nowo\BeaconBundle\Usage\Spool\UsageSpoolInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

use function array_shift;
use function count;
use function ctype_digit;
use function function_exists;
use function gzencode;
use function hash;
use function intdiv;
use function is_string;
use function max;
use function microtime;
use function min;
use function strlen;
use function substr;
use function trim;

use const INF;

/**
 * Sends the usage counts to Beacon's usage ingest (`POST /api/ingest/v1/{projectId}/usage`, payload version 1, Beacon
 * ≥ 1.219), driven by a second `MetricsFlushListener` ({@see PeriodicExporterInterface}).
 *
 * - Persistent process (FrankenPHP worker, `messenger:consume`; the listener calls {@see flushIfDue()} and
 *   {@see armShutdown()}): the counts stay in the process's aggregator and are sent every `flush_interval`.
 * - Classic process (PHP-FPM, CGI, one-shot commands; the listener calls {@see flush()} at every terminate): with a
 *   shared store ({@see UsageSpoolInterface}) each process adds its counts to it, and at most once per `min_interval`
 *   one process (the one that gets the lock) takes them all and sends them.
 *
 * Answers (Beacon `docs/dev/USAGE-INGEST.md`, as confirmed for 1.219):
 *
 * | Answer | What the exporter does |
 * | --- | --- |
 * | 2xx (also `"duplicate": true`) | done |
 * | 401 | wrong key or the project's Usage feature off: drops what it holds and pauses {@see STOP_SHORT_SECONDS} |
 * | 403 | ingest disabled: drops what it holds and pauses {@see STOP_SHORT_SECONDS} |
 * | 404, 405 | unknown project or a Beacon older than 1.219: drops what it holds and pauses {@see STOP_LONG_SECONDS} |
 * | 413, 422, 400, other | drops the batch (never retried or split); logged at most once per hour with the status only |
 * | 429 | keeps the batch (same id) and waits `Retry-After` (at most {@see MAX_RETRY_AFTER} s), else {@see RATE_LIMIT_SECONDS} |
 * | 408, 5xx, network error | keeps the batch (same id), pauses one interval, then two; dropped after {@see MAX_ATTEMPTS} attempts |
 *
 * During a 401/403/404/405 pause what is counted is dropped at every flush (Beacon would refuse it); during a
 * 429/5xx pause it is kept (bounded) for after the pause. Every pause is shared through a small cache item (per Beacon
 * host, project and deploy) so that classic processes respect it too. It never retries in a loop: at most one attempt
 * per batch and flush.
 *
 * Hours that have not started on this server's clock are never sent (Beacon ≥ 1.219 accepts up to 5 minutes ahead);
 * hours older than {@see MAX_AGE_HOURS} are left out.
 *
 * Never throws; logs with a status or a class name — never a URL, a credential, a token or a body.
 *
 * @internal
 */
final class UsageExporter implements PeriodicExporterInterface
{
    public const BACKOFF_KEY = 'nowo_beacon_usage_backoff';

    public const MAX_ATTEMPTS = 3;

    /** Pause after 404/405 (unknown project, Beacon older than 1.219). */
    public const STOP_LONG_SECONDS = 86400;

    /** Pause after 401 (wrong key or Usage off) and 403 (ingest disabled). */
    public const STOP_SHORT_SECONDS = 3600;

    /** Pause after a 429 without a readable `Retry-After`. */
    public const RATE_LIMIT_SECONDS = 300;

    public const MAX_RETRY_AFTER = 3600;

    /** Statuses that drop a batch are logged at most once per this many seconds. */
    public const REFUSED_LOG_SECONDS = 3600;

    /** Cache value of a pause during which the counts are dropped. */
    private const STOP = 'stop';

    /** Cache value of a pause during which the counts are kept. */
    private const RETRY = 'retry';

    /** Beacon accepts hours up to 48 hours old; one hour of margin for the clock difference. */
    public const MAX_AGE_HOURS = 47;

    /** Bodies above this many bytes are sent gzip-encoded (when ext-zlib is loaded). */
    public const GZIP_FROM = 1024;

    private const MESSAGE = 'Beacon usage export failed.';

    /** @var list<UsageBatch> batches of one drained window, waiting for an answer */
    private array $outbox = [];

    private float $lastFlushAt;

    /** @var array<string, float> reason => last log time (bounded) */
    private array $loggedAt = [];

    private bool $shutdownArmed = false;

    private float $backoffUntil = 0.0;

    private bool $backoffStops = false;

    /** Whether the listener drives this process as a persistent one (it called armShutdown() or flushIfDue()). */
    private bool $persistent = false;

    private string $backoffKey = self::BACKOFF_KEY;

    private readonly HttpClientInterface $httpClient;

    private readonly string $clientName;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param string $deployMarker part of the pause cache key, so that a deploy (new release or directory) starts again
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     * @param FirstFlushDelay|null $firstDelay delay of the first {@see flushIfDue()}; null = one `$flushInterval`
     */
    public function __construct(
        private readonly UsageAggregator $aggregator,
        private readonly MetricsDsnSource $dsnSource,
        HttpClientInterface $httpClient,
        private readonly UsageBatchEncoder $encoder = new UsageBatchEncoder(),
        private readonly int $flushInterval = 300,
        private readonly float $timeout = 1.0,
        bool $verifyPeer = true,
        private readonly ?LoggerInterface $logger = null,
        ?string $clientName = null,
        ?Closure $now = null,
        private readonly ?CacheItemPoolInterface $backoffCache = null,
        private readonly string $deployMarker = '',
        private readonly bool $gzip = true,
        private readonly ?UsageSpoolInterface $spool = null,
        private readonly int $minInterval = 60,
        ?FirstFlushDelay $firstDelay = null,
    ) {
        $this->httpClient = new ExplicitTlsHttpClient($httpClient, $verifyPeer);
        $this->clientName = $clientName ?? ClientUserAgent::resolve();
        $this->now        = $now ?? static fn (): float => microtime(true);
        // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
        $this->lastFlushAt = ($this->now)();
        if ($firstDelay instanceof FirstFlushDelay) {
            // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
            $this->lastFlushAt -= $this->flushInterval - $firstDelay->seconds($this->flushInterval);
        }
    }

    public function flushIfDue(): bool
    {
        // @igor-ignore - Process lifecycle flag (persistent process), no request data.
        $this->persistent = true;
        if (($this->now)() - $this->lastFlushAt < $this->flushInterval) {
            return false;
        }

        $this->flush();

        return true;
    }

    public function flush(): void
    {
        $now = ($this->now)();
        // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
        $this->lastFlushAt = $now;

        try {
            if ($this->spool instanceof UsageSpoolInterface && !$this->persistent) {
                $this->flushShared($this->spool, $now);

                return;
            }

            if ($this->outbox === [] && $this->aggregator->isEmpty()) {
                return;
            }

            $dsn = $this->target();
            if (!$dsn instanceof BeaconDsn) {
                return;
            }

            if ($this->backedOff()) {
                if ($this->backoffStops) {
                    $this->aggregator->drain();
                }

                return;
            }

            [$oldest, $newest] = $this->hours($now);
            // A batch kept from an earlier flush goes first; what was counted meanwhile follows if it went through.
            if ($this->outbox !== [] && !$this->send($dsn, $oldest)) {
                return;
            }

            if ($this->aggregator->isEmpty()) {
                return;
            }

            // @igor-ignore - Bounded outbox (one drained window), emptied by send().
            $this->outbox = $this->encoder->encode($this->aggregator->drain(), $oldest, $newest);
            $this->send($dsn, $oldest);
        } catch (Throwable $exception) {
            $this->log($exception::class);
        }
    }

    public function complete(): void
    {
        // Synchronous: every answer is read in flush().
    }

    public function shutdown(): void
    {
        $this->flush();
    }

    public function armShutdown(): bool
    {
        // @igor-ignore - Process lifecycle flag (persistent process), no request data.
        $this->persistent = true;
        if ($this->shutdownArmed) {
            return false;
        }

        // @igor-ignore - Process lifecycle flag, no request data.
        $this->shutdownArmed = true;

        return true;
    }

    /**
     * Number of batches kept for a later attempt.
     */
    public function pendingBatches(): int
    {
        return count($this->outbox);
    }

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['pending_batches' => count($this->outbox)];
    }

    /**
     * Classic process: adds this request's counts to the shared store; once per `min_interval` the process that gets
     * the lock takes everything and sends it. The batches still to send go back to the store (same ids).
     */
    private function flushShared(UsageSpoolInterface $spool, float $now): void
    {
        $dsn = $this->target();
        if (!$dsn instanceof BeaconDsn) {
            return;
        }

        $stopped = $this->backedOff() && $this->backoffStops;
        if (!$this->aggregator->isEmpty()) {
            $window = $this->aggregator->drain();
            if (!$stopped) {
                $spool->push($window);
            }
        }

        if (!$spool->due($now, $this->minInterval) || ($this->backedOff() && !$stopped) || !$spool->lock()) {
            return;
        }

        try {
            $spool->flushed($now);
            [$oldest, $newest] = $this->hours($now);
            $encoder           = $this->encoder;
            // @igor-ignore - Bounded outbox of this flush, handed back to the store below.
            $this->outbox = $spool->claim(static fn (UsageWindow $window): array => $encoder->encode($window, $oldest, $newest));
            if ($stopped) {
                // Beacon refuses what is counted during this pause: nothing is kept.
                // @igor-ignore - Bounded outbox of this flush, emptied here.
                $this->outbox = [];
            } else {
                $this->send($dsn, $oldest);
            }

            $spool->saveOutbox($this->outbox);
        } finally {
            // @igor-ignore - Bounded outbox of this flush, emptied here.
            $this->outbox = [];
            $spool->unlock();
        }
    }

    /**
     * The configured Beacon target, and the back-off key of it (never a key: host, project and deploy). Without one
     * the counts are dropped.
     */
    private function target(): ?BeaconDsn
    {
        $dsn = $this->dsnSource->current();
        if (!$dsn instanceof BeaconDsn) {
            $this->aggregator->drain();
            // @igor-ignore - Bounded outbox of the intentionally shared aggregate, emptied here.
            $this->outbox = [];

            return null;
        }

        // Per Beacon target and deploy, so one host's outage never pauses another's.
        // @igor-ignore - Process-level back-off key, derived from the configured target.
        $this->backoffKey = self::BACKOFF_KEY . '_' . substr(hash('sha256', $dsn->getHost() . '/' . $dsn->getProjectId() . '/' . $this->deployMarker), 0, 16);

        return $dsn;
    }

    /**
     * Oldest hour Beacon accepts and the current hour (UTC hour starts in Unix seconds): later hours are never sent.
     *
     * @return array{0: int, 1: int}
     */
    private function hours(float $now): array
    {
        $hour = intdiv((int) $now, 3600);

        return [($hour - self::MAX_AGE_HOURS) * 3600, $hour * 3600];
    }

    /**
     * Sends the outbox in order. Returns whether it was emptied without a pause.
     */
    private function send(BeaconDsn $dsn, int $oldest): bool
    {
        while ($this->outbox !== []) {
            $batch = $this->outbox[0];
            if ($batch->oldestHour < $oldest) {
                // Beacon would refuse the whole batch (an hour more than 48 hours old).
                $this->drop();
                $this->log('batch older than ' . self::MAX_AGE_HOURS . ' hours');

                continue;
            }

            [$status, $retryAfter] = $this->post($batch, $dsn);
            if (!$this->answered($batch, $status, $retryAfter)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Applies Beacon's answer to the first batch of the outbox. Returns whether the next batch may be sent now.
     *
     * @param int $status 0 for a network error
     */
    private function answered(UsageBatch $batch, int $status, ?string $retryAfter): bool
    {
        if ($status >= 200 && $status < 300) {
            $this->drop();

            return true;
        }

        switch (true) {
            case $status === 401 || $status === 403:
                $this->stop(self::STOP_SHORT_SECONDS);
                $this->log('HTTP ' . $status . ($status === 401 ? ' (wrong key, or the project\'s Usage feature is off)' : ' (ingest disabled)') . ': paused for one hour');

                return false;

            case $status === 404 || $status === 405:
                $this->stop(self::STOP_LONG_SECONDS);
                $this->log('HTTP ' . $status . ' (unknown project or Beacon older than 1.219): paused for 24 hours');

                return false;

            case $status === 429:
                $this->pause($this->retryAfter($retryAfter), self::RETRY);
                $this->log('HTTP 429');

                return false;

            case $status === 0 || $status === 408 || $status >= 500:
                $attempted = $batch->attempted();
                if ($attempted->attempts >= self::MAX_ATTEMPTS) {
                    $this->drop();
                } else {
                    // @igor-ignore - Bounded outbox: the same batch (same id) for the next attempt.
                    $this->outbox[0] = $attempted;
                }

                // Back-off: one interval after the first failure, two after the second.
                $this->pause($this->interval() * $attempted->attempts, self::RETRY);
                if ($status !== 0) {
                    $this->log('HTTP ' . $status);
                }

                return false;

            default:
                // 413, 422, 400, …: the batch is never retried or split.
                $this->drop();
                $this->log('HTTP ' . $status, self::REFUSED_LOG_SECONDS);

                return true;
        }
    }

    /**
     * @return array{0: int, 1: string|null} status (0 on a network error), Retry-After
     */
    private function post(UsageBatch $batch, BeaconDsn $dsn): array
    {
        $headers = [
            'Content-Type'  => 'application/json',
            'User-Agent'    => $this->clientName,
            'X-Beacon-Auth' => $dsn->getBeaconAuthHeader(),
        ];
        $body = $batch->body;
        if ($this->gzip && strlen($body) >= self::GZIP_FROM && function_exists('gzencode')) {
            $encoded = gzencode($body, 6);
            if (is_string($encoded)) {
                $body                        = $encoded;
                $headers['Content-Encoding'] = 'gzip';
            }
        }

        try {
            $response = $this->httpClient->request('POST', IngestPaths::projectPathUrl($dsn, '/usage', true), [
                'headers'      => $headers,
                'body'         => $body,
                'timeout'      => $this->timeout,
                'max_duration' => $this->timeout,
                // Never follow a redirect: it would carry the Beacon credentials to another host.
                'max_redirects' => 0,
            ]);
            $status  = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $response->cancel();
        } catch (Throwable $exception) {
            $this->log($exception::class);

            return [0, null];
        }

        return [$status, $headers['retry-after'][0] ?? null];
    }

    /**
     * Seconds of a `Retry-After` header (seconds or an HTTP date), between 1 and {@see MAX_RETRY_AFTER};
     * {@see RATE_LIMIT_SECONDS} when it is missing or unreadable.
     */
    private function retryAfter(?string $value): int
    {
        $value = trim((string) $value);
        if ($value !== '' && ctype_digit($value)) {
            return max(1, min(self::MAX_RETRY_AFTER, (int) $value));
        }

        $date = $value === '' ? false : DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            return self::RATE_LIMIT_SECONDS;
        }

        return max(1, min(self::MAX_RETRY_AFTER, $date->getTimestamp() - (int) ($this->now)()));
    }

    private function drop(): void
    {
        // @igor-ignore - Bounded outbox of the intentionally shared aggregate, drained here.
        array_shift($this->outbox);
    }

    /**
     * Logs a reason at most once per `$every` seconds (one interval by default), in this process and — through the
     * pause cache — across classic processes. The reason is a status or a class name.
     */
    private function log(string $reason, ?int $every = null): void
    {
        $now = ($this->now)();
        $every ??= $this->interval();
        if ($now - ($this->loggedAt[$reason] ?? -INF) < $every) {
            return;
        }

        if (count($this->loggedAt) >= 32) {
            // @igor-ignore - Process-level log throttle, bounded to 32 reasons.
            $this->loggedAt = [];
        }

        // @igor-ignore - Process-level log throttle, bounded to 32 reasons.
        $this->loggedAt[$reason] = $now;
        if ($this->backoffCache instanceof CacheItemPoolInterface) {
            try {
                $item = $this->backoffCache->getItem(self::BACKOFF_KEY . '_log_' . substr(hash('sha256', $reason), 0, 16));
                if ($item->isHit()) {
                    return;
                }

                $this->backoffCache->save($item->set(true)->expiresAfter($every));
            } catch (Throwable) {
                // The in-process throttle still applies.
            }
        }

        $this->logger?->warning(self::MESSAGE, ['reason' => $reason]);
    }

    /**
     * Interval between two exports of this process model.
     */
    private function interval(): int
    {
        return $this->spool instanceof UsageSpoolInterface && !$this->persistent ? $this->minInterval : $this->flushInterval;
    }

    /**
     * Drops what is held and pauses; what is counted during the pause is dropped too.
     */
    private function stop(int $seconds): void
    {
        // @igor-ignore - Bounded outbox of the intentionally shared aggregate, emptied here.
        $this->outbox = [];
        $this->pause($seconds, self::STOP);
    }

    /**
     * Whether a pause is on (and whether it drops what is counted): in memory for a persistent process, through a
     * small cache item for the others.
     */
    private function backedOff(): bool
    {
        if (($this->now)() < $this->backoffUntil) {
            return true;
        }

        try {
            $item = $this->backoffCache?->getItem($this->backoffKey);
            if ($item?->isHit() !== true) {
                return false;
            }

            // @igor-ignore - Process-level back-off state, read from the shared pause item.
            $this->backoffStops = $item->get() === self::STOP;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function pause(int $seconds, string $kind): void
    {
        // @igor-ignore - Process-level back-off deadline of the intentionally shared aggregate.
        $this->backoffUntil = ($this->now)() + $seconds;
        // @igor-ignore - Process-level back-off state of the intentionally shared aggregate.
        $this->backoffStops = $kind === self::STOP;
        if (!$this->backoffCache instanceof CacheItemPoolInterface) {
            return;
        }

        try {
            $this->backoffCache->save($this->backoffCache->getItem($this->backoffKey)->set($kind)->expiresAfter($seconds));
        } catch (Throwable) {
            // The in-memory deadline still applies.
        }
    }
}
