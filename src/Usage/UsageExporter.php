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
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Metrics\PeriodicExporterInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

use function array_shift;
use function array_splice;
use function count;
use function ctype_digit;
use function function_exists;
use function gzencode;
use function hash;
use function in_array;
use function intdiv;
use function is_string;
use function max;
use function microtime;
use function min;
use function preg_match;
use function strlen;
use function substr;
use function trim;

use const INF;

/**
 * Sends the usage counts to Beacon's usage ingest (`POST /api/ingest/v1/{projectId}/usage`, payload version 1, Beacon
 * ≥ 1.219), with the same flush, back-off and worker rules as the metrics exporter ({@see PeriodicExporterInterface},
 * driven by a second `MetricsFlushListener`).
 *
 * Answers (Beacon `docs/dev/USAGE-INGEST.md`):
 *
 * | Answer | What the exporter does |
 * | --- | --- |
 * | 2xx (also `"duplicate": true`) | done |
 * | 401, 404, 405 | drops what it holds and sends nothing for {@see STOP_SECONDS} (bad credentials, unknown project, the project's Usage feature off, or a Beacon older than 1.219); a deploy with another `release` or project directory starts again |
 * | 403 | ingest disabled: drops what it holds, pauses {@see DISABLED_SECONDS} |
 * | 413 | splits the batch (new ids, the refused one was not stored); sent at the next flush |
 * | 429 | keeps the batch (same id) and waits `Retry-After` (at most {@see MAX_RETRY_AFTER} s) |
 * | 408, 5xx, network error | keeps the batch (same id), pauses one `flush_interval`; dropped after {@see MAX_ATTEMPTS} attempts |
 * | 400, 422, other | drops the batch and logs it (422: Beacon's fixed text) |
 *
 * It never retries in a loop: at most one attempt per batch and flush, and every pause is shared through a small cache
 * item (per Beacon host and project) so that classic processes respect it too. While paused nothing is drained: the
 * bounded aggregator keeps counting and the hours that grow too old for Beacon are left out at the next export.
 *
 * Never throws; logs at most once per reason and `flush_interval`, with a status, a class name or Beacon's fixed text —
 * never a URL, a credential, a token or a body.
 *
 * @internal
 */
final class UsageExporter implements PeriodicExporterInterface
{
    public const BACKOFF_KEY = 'nowo_beacon_usage_backoff';

    public const MAX_ATTEMPTS = 3;

    public const STOP_SECONDS = 86400;

    public const DISABLED_SECONDS = 3600;

    public const MAX_RETRY_AFTER = 3600;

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

    private string $backoffKey = self::BACKOFF_KEY;

    private readonly HttpClientInterface $httpClient;

    private readonly string $clientName;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param string $deployMarker part of the pause cache key, so that a deploy (new release or directory) starts again
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     */
    public function __construct(
        private readonly UsageAggregator $aggregator,
        private readonly MetricsDsnSource $dsnSource,
        HttpClientInterface $httpClient,
        private readonly UsageBatchEncoder $encoder = new UsageBatchEncoder(),
        private readonly int $flushInterval = 300,
        private readonly float $timeout = 2.0,
        bool $verifyPeer = true,
        private readonly ?LoggerInterface $logger = null,
        ?string $clientName = null,
        ?Closure $now = null,
        private readonly ?CacheItemPoolInterface $backoffCache = null,
        private readonly string $deployMarker = '',
        private readonly bool $gzip = true,
    ) {
        $this->httpClient = new ExplicitTlsHttpClient($httpClient, $verifyPeer);
        $this->clientName = $clientName ?? ClientUserAgent::resolve();
        $this->now        = $now ?? static fn (): float => microtime(true);
        // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
        $this->lastFlushAt = ($this->now)();
    }

    public function flushIfDue(): bool
    {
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
            if ($this->outbox === [] && $this->aggregator->isEmpty()) {
                return;
            }

            $dsn = $this->dsnSource->current();
            if (!$dsn instanceof BeaconDsn) {
                $this->aggregator->drain();
                // @igor-ignore - Bounded outbox of the intentionally shared aggregate, emptied here.
                $this->outbox = [];

                return;
            }

            // Per Beacon target and deploy (never a key), so one host's outage never pauses another's.
            // @igor-ignore - Process-level back-off key, derived from the configured target.
            $this->backoffKey = self::BACKOFF_KEY . '_' . substr(hash('sha256', $dsn->getHost() . '/' . $dsn->getProjectId() . '/' . $this->deployMarker), 0, 16);
            if ($this->backedOff()) {
                return;
            }

            $oldest = (intdiv((int) $now, 3600) - self::MAX_AGE_HOURS) * 3600;
            // A batch kept from an earlier flush goes first; what was counted meanwhile follows if it went through.
            if ($this->outbox !== [] && !$this->send($dsn, $oldest)) {
                return;
            }

            if ($this->aggregator->isEmpty()) {
                return;
            }

            // @igor-ignore - Bounded outbox (one drained window), emptied by send().
            $this->outbox = $this->encoder->encode($this->aggregator->drain(), $oldest);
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

            [$status, $retryAfter, $text] = $this->post($batch, $dsn);
            if (!$this->answered($batch, $status, $retryAfter, $text)) {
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
    private function answered(UsageBatch $batch, int $status, ?string $retryAfter, string $text): bool
    {
        if ($status >= 200 && $status < 300) {
            $this->drop();

            return true;
        }

        switch (true) {
            case in_array($status, [401, 404, 405], true):
                // @igor-ignore - Bounded outbox of the intentionally shared aggregate, emptied here.
                $this->outbox = [];
                $this->pause(self::STOP_SECONDS);
                $this->log('HTTP ' . $status . ($status === 401 ? ' (credentials, unknown project or the project\'s Usage feature is off)' : ' (Beacon older than 1.219)') . ': paused for 24 hours');

                return false;

            case $status === 403:
                // @igor-ignore - Bounded outbox of the intentionally shared aggregate, emptied here.
                $this->outbox = [];
                $this->pause(self::DISABLED_SECONDS);
                $this->log('HTTP 403 (ingest disabled): paused for one hour');

                return false;

            case $status === 413:
                $this->drop();
                $parts = $this->encoder->split($batch);
                // @igor-ignore - Bounded outbox: the parts of the refused batch replace it.
                array_splice($this->outbox, 0, 0, $parts);
                $this->log($parts === [] ? 'HTTP 413 (cannot be split, dropped)' : 'HTTP 413 (split, sent at the next flush)');

                return false;

            case $status === 429:
                $this->pause($this->retryAfter($retryAfter));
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

                $this->pause($this->flushInterval);
                if ($status !== 0) {
                    $this->log('HTTP ' . $status);
                }

                return false;

            default:
                $this->drop();
                $this->log('HTTP ' . $status . ($status === 422 && preg_match('/^invalid usage payload: [\x20-\x7E]{1,300}$/', $text) === 1 ? ': ' . $text : ''));

                return true;
        }
    }

    /**
     * @return array{0: int, 1: string|null, 2: string} status (0 on a network error), Retry-After, Beacon's text (422 only)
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
            $text    = $status === 422 ? trim(substr($response->getContent(false), 0, 512)) : '';
            $response->cancel();
        } catch (Throwable $exception) {
            $this->log($exception::class);

            return [0, null, ''];
        }

        return [$status, $headers['retry-after'][0] ?? null, $text];
    }

    /**
     * Seconds of a `Retry-After` header (seconds or an HTTP date), between 1 and {@see MAX_RETRY_AFTER}; one
     * `flush_interval` when it is missing or unreadable.
     */
    private function retryAfter(?string $value): int
    {
        $value = trim((string) $value);
        if ($value !== '' && ctype_digit($value)) {
            return max(1, min(self::MAX_RETRY_AFTER, (int) $value));
        }

        $date = $value === '' ? false : DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));
        if ($date === false) {
            return $this->flushInterval;
        }

        return max(1, min(self::MAX_RETRY_AFTER, $date->getTimestamp() - (int) ($this->now)()));
    }

    private function drop(): void
    {
        // @igor-ignore - Bounded outbox of the intentionally shared aggregate, drained here.
        array_shift($this->outbox);
    }

    /**
     * Logs a reason at most once per flush interval; the reason is a status, a class name or Beacon's fixed text.
     */
    private function log(string $reason): void
    {
        $now = ($this->now)();
        if ($now - ($this->loggedAt[$reason] ?? -INF) < $this->flushInterval) {
            return;
        }

        if (count($this->loggedAt) >= 32) {
            // @igor-ignore - Process-level log throttle, bounded to 32 reasons.
            $this->loggedAt = [];
        }

        // @igor-ignore - Process-level log throttle, bounded to 32 reasons.
        $this->loggedAt[$reason] = $now;
        $this->logger?->warning(self::MESSAGE, ['reason' => $reason]);
    }

    /**
     * Whether a pause is on: in memory for a persistent process, through a small cache item for the others.
     */
    private function backedOff(): bool
    {
        if (($this->now)() < $this->backoffUntil) {
            return true;
        }

        try {
            return $this->backoffCache?->hasItem($this->backoffKey) === true;
        } catch (Throwable) {
            return false;
        }
    }

    private function pause(int $seconds): void
    {
        // @igor-ignore - Process-level back-off deadline of the intentionally shared aggregate.
        $this->backoffUntil = ($this->now)() + $seconds;
        if (!$this->backoffCache instanceof CacheItemPoolInterface) {
            return;
        }

        try {
            $this->backoffCache->save($this->backoffCache->getItem($this->backoffKey)->set(true)->expiresAfter($seconds));
        } catch (Throwable) {
            // The in-memory deadline still applies.
        }
    }
}
