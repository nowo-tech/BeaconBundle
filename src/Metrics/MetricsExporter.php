<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Closure;
use Nowo\BeaconBundle\Client\ClientUserAgent;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Envelope\ExplicitTlsHttpClient;
use Nowo\BeaconBundle\Ingest\IngestPathResolver;
use Nowo\BeaconBundle\Ingest\IngestPaths;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

use function array_chunk;
use function array_slice;
use function array_unshift;
use function count;
use function hash;
use function memory_get_peak_usage;
use function microtime;
use function strpos;
use function substr;

/**
 * Exports the aggregated metrics as OTLP/HTTP protobuf (delta temporality) to the project's metrics route, with the
 * same `X-Beacon-Auth` header, TLS settings and ingest path negotiation as the Envelope transport.
 *
 * - At most {@see MAX_POINTS_PER_REQUEST} data points per request; `beacon.metrics.dropped` rides in the first one.
 * - Synchronous by default; with `$async` the POSTs are only started and their status is read by {@see complete()}
 *   (at most {@see MAX_PENDING} stay open).
 * - Never throws and never breaks the host: a failure is logged once per `$logInterval` seconds, with the HTTP status
 *   or the exception class only (no URL, no credentials), and the window is lost (no unbounded buffering).
 */
final class MetricsExporter implements PeriodicExporterInterface
{
    public const MAX_POINTS_PER_REQUEST = 512;

    public const MAX_PENDING = 8;

    public const SCOPE_NAME = 'nowo-tech/beacon-bundle';

    public const DROPPED_METRIC = 'beacon.metrics.dropped';

    public const MEMORY_METRIC = 'process.memory.peak';

    public const BACKOFF_KEY = 'nowo_beacon_metrics_backoff';

    /** @var list<array{0: ResponseInterface, 1: bool, 2: string, 3: BeaconDsn}> response, versioned path, body, DSN */
    private array $pending = [];

    private float $lastFlushAt;

    private float $lastLoggedAt = 0.0;

    private bool $shutdownArmed = false;

    private float $backoffUntil = 0.0;

    private string $backoffKey = self::BACKOFF_KEY;

    private readonly HttpClientInterface $httpClient;

    private readonly string $clientName;

    private readonly OtlpMetricsEncoder $encoder;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param array<string, string> $resourceAttributes
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     * @param int|null $backoff seconds without exports after a failed one (`metrics.backoff`); null = `$flushInterval`
     * @param FirstFlushDelay|null $firstDelay delay of the first {@see flushIfDue()}; null = one `$flushInterval`
     */
    public function __construct(
        private readonly MetricAggregator $aggregator,
        private readonly MetricsDsnSource $dsnSource,
        HttpClientInterface $httpClient,
        private readonly IngestPathResolver $ingestPaths,
        private readonly array $resourceAttributes = [],
        private readonly int $flushInterval = 60,
        private readonly bool $recordMemory = true,
        private readonly bool $async = false,
        private readonly float $timeout = 5.0,
        bool $verifyPeer = true,
        private readonly ?LoggerInterface $logger = null,
        ?string $clientName = null,
        ?Closure $now = null,
        private readonly ?CacheItemPoolInterface $backoffCache = null,
        private readonly ?int $backoff = null,
        ?FirstFlushDelay $firstDelay = null,
    ) {
        $this->httpClient = new ExplicitTlsHttpClient($httpClient, $verifyPeer);
        $this->clientName = $clientName ?? ClientUserAgent::resolve();
        $this->encoder    = new OtlpMetricsEncoder();
        $this->now        = $now ?? static fn (): float => microtime(true);
        // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
        $this->lastFlushAt = ($this->now)();
        if ($firstDelay instanceof FirstFlushDelay) {
            // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
            $this->lastFlushAt -= $this->flushInterval - $firstDelay->seconds($this->flushInterval);
        }
    }

    /**
     * Exports when `flush_interval` seconds have passed since the last export. Returns whether it did.
     */
    public function flushIfDue(): bool
    {
        if (($this->now)() - $this->lastFlushAt < $this->flushInterval) {
            return false;
        }

        $this->flush();

        return true;
    }

    /**
     * Exports the current window now. Never throws.
     */
    public function flush(): void
    {
        // @igor-ignore - Process-level export timer of the intentionally shared aggregate.
        $this->lastFlushAt = ($this->now)();

        try {
            // A window with nothing measured (health probe, cache:clear) is never exported just for the gauge.
            if ($this->recordMemory && $this->aggregator->seriesCount() > 0) {
                $this->aggregator->gauge(self::MEMORY_METRIC, (float) memory_get_peak_usage(true), [], true, 'By');
            }

            $snapshot = $this->aggregator->drain();
            if ($snapshot->isEmpty()) {
                return;
            }

            $dsn = $this->dsnSource->current();
            if (!$dsn instanceof BeaconDsn) {
                return;
            }

            // Per Beacon target (host + project id, never a key), so one host's outage never pauses another's.
            // @igor-ignore - Process-level back-off key, derived from the configured target.
            $this->backoffKey = self::BACKOFF_KEY . '_' . substr(hash('sha256', $dsn->getHost() . '/' . $dsn->getProjectId()), 0, 16);
            if ($this->backedOff()) {
                return;
            }

            $this->export($snapshot, $dsn);
        } catch (Throwable $exception) {
            $this->failed($exception::class);
        }
    }

    /**
     * Reads the status of the POSTs an async export started and logs a failure (once per interval). Never throws.
     */
    public function complete(): void
    {
        $pending = $this->pending;
        // @igor-ignore - Bounded in-flight list of the current export, drained here.
        $this->pending = [];
        foreach ($pending as $entry) {
            $this->finish($entry);
        }
    }

    /**
     * Exports what is left when a persistent process ends. Registered once by {@see armShutdown()}.
     */
    public function shutdown(): void
    {
        $this->flush();
        $this->complete();
    }

    /**
     * Whether {@see shutdown()} was armed already; arming happens once per process.
     */
    public function armShutdown(): bool
    {
        if ($this->shutdownArmed) {
            return false;
        }

        // @igor-ignore - Process lifecycle flag, no request data.
        $this->shutdownArmed = true;

        return true;
    }

    private function export(MetricSnapshot $snapshot, BeaconDsn $dsn): void
    {
        $points = $snapshot->points;
        if ($snapshot->dropped > 0) {
            array_unshift($points, new MetricPoint(MetricPoint::COUNTER, self::DROPPED_METRIC, '1', [], (float) $snapshot->dropped));
        }

        // `beacon-bundle/1.29.0` → `1.29.0`.
        $version = substr($this->clientName, (int) strpos($this->clientName, '/') + 1);
        foreach (array_chunk($points, self::MAX_POINTS_PER_REQUEST) as $chunk) {
            $body = $this->encoder->encode($this->resourceAttributes, self::SCOPE_NAME, $version, $snapshot->startNanos, $snapshot->endNanos, $chunk);
            $this->post($body, $dsn);
        }
    }

    private function post(string $body, BeaconDsn $dsn): void
    {
        $versioned = $this->ingestPaths->useVersioned($dsn);
        $response  = $this->request($body, $dsn, $versioned);
        if ($this->async) {
            while (count($this->pending) >= self::MAX_PENDING) {
                $oldest = $this->pending[0];
                // @igor-ignore - Bounded in-flight list of the current export, drained by complete().
                $this->pending = array_slice($this->pending, 1);
                $this->finish($oldest);
            }

            // @igor-ignore - Bounded in-flight list of the current export, drained by complete().
            $this->pending[] = [$response, $versioned, $body, $dsn];

            return;
        }

        $this->finish([$response, $versioned, $body, $dsn]);
    }

    private function request(string $body, BeaconDsn $dsn, bool $versioned): ResponseInterface
    {
        return $this->httpClient->request('POST', IngestPaths::otlpUrl($dsn, 'metrics', $versioned), [
            'headers' => [
                'Content-Type'  => 'application/x-protobuf',
                'User-Agent'    => $this->clientName,
                'X-Beacon-Auth' => $dsn->getBeaconAuthHeader(),
            ],
            'body'         => $body,
            'timeout'      => $this->timeout,
            'max_duration' => $this->timeout,
            // Never follow a redirect: it would carry the Beacon credentials to another host.
            'max_redirects' => 0,
        ]);
    }

    /**
     * @param array{0: ResponseInterface, 1: bool, 2: string, 3: BeaconDsn} $entry
     */
    private function finish(array $entry): void
    {
        [$response, $versioned, $body, $dsn] = $entry;

        try {
            $status = $response->getStatusCode();
            if ($versioned && $this->ingestPaths->versionedAnswered($dsn, $status)) {
                $response->cancel();
                $legacy       = $this->request($body, $dsn, false);
                $legacyStatus = $legacy->getStatusCode();
                $this->ingestPaths->legacyAnswered($dsn, $legacyStatus);
                $status = $legacyStatus;
            }
        } catch (Throwable $exception) {
            $this->failed($exception::class);

            return;
        }

        if ($status < 200 || $status >= 300) {
            $this->failed('HTTP ' . $status);
        }
    }

    /**
     * Logs a failed export at most once per flush interval; the reason is a status or a class name, nothing else.
     */
    private function failed(string $reason): void
    {
        $now = ($this->now)();
        $this->backOff($now);
        if ($now - $this->lastLoggedAt < $this->flushInterval) {
            return;
        }

        // @igor-ignore - Process-level log throttle of the intentionally shared aggregate.
        $this->lastLoggedAt = $now;
        $this->logger?->warning('Beacon metrics export failed.', ['reason' => $reason]);
    }

    /**
     * Whether a recent export failed: no export for `metrics.backoff` seconds (one `flush_interval` by default), so an unreachable or overloaded Beacon costs
     * one attempt per interval instead of one per request. A persistent process keeps the deadline in memory; classic
     * processes share it through a small cache item.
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

    private function backOff(float $now): void
    {
        $seconds = $this->backoff ?? $this->flushInterval;
        // @igor-ignore - Process-level back-off deadline of the intentionally shared aggregate.
        $this->backoffUntil = $now + $seconds;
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
