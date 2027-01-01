<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Ingest\IngestPathResolver;
use Nowo\BeaconBundle\Metrics\FirstFlushDelay;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\Metrics\ProtobufReader as P;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Throwable;

use function count;
use function str_contains;

#[CoversClass(MetricsExporter::class)]
#[CoversClass(MetricsDsnSource::class)]
final class MetricsExporterTest extends TestCase
{
    private const DSN = 'https://pubkey:secretkey@beacon.example.test/42';

    private float $time = 5000.0;

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    private MetricAggregator $aggregator;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->aggregator = new MetricAggregator(10000, [], fn (): float => $this->time);
        $this->logger     = new ArrayLogger();
    }

    /**
     * @param list<int|string|Throwable> $statuses
     * @param 'auto'|'legacy'|'versioned' $mode
     */
    private function exporter(array $statuses = [], bool $async = false, bool $memory = false, string $dsn = self::DSN, string $mode = 'auto', ?CacheItemPoolInterface $cache = null, ?int $backoff = null, ?FirstFlushDelay $firstDelay = null): MetricsExporter
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$statuses): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $next             = array_shift($statuses) ?? 202;
            if ($next instanceof Throwable) {
                throw $next;
            }

            if ($next === 'error') {
                return new MockResponse('', ['error' => 'connection refused: pubkey:secretkey']);
            }

            return new MockResponse('', ['http_code' => $next]);
        });

        return new MetricsExporter(
            $this->aggregator,
            new MetricsDsnSource(new BeaconDsnParser(), $dsn),
            $client,
            new IngestPathResolver($mode),
            ['host.name' => 'web-1'],
            60,
            $memory,
            $async,
            5.0,
            true,
            $this->logger,
            'beacon-bundle/1.29.0',
            fn (): float => $this->time,
            $cache,
            $backoff,
            $firstDelay,
        );
    }

    public function testFlushPostsProtobufToTheVersionedMetricsRoute(): void
    {
        $exporter = $this->exporter();
        $this->aggregator->counter('jobs.done', 3.0, [], true);

        $exporter->flush();

        self::assertCount(1, $this->requests);
        $request = $this->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://beacon.example.test/api/ingest/v1/42/otlp/v1/metrics', $request['url']);
        $headers = implode("\n", $request['options']['headers']);
        self::assertStringContainsString('Content-Type: application/x-protobuf', $headers);
        self::assertStringContainsString('X-Beacon-Auth:', $headers);
        self::assertStringContainsString('User-Agent: beacon-bundle/1.29.0', $headers);
        self::assertSame(0, $request['options']['max_redirects']);
        self::assertSame([], $this->logger->records);

        $body    = (string) $request['options']['body'];
        $scope   = (string) P::first((string) P::first($body, 1), 2);
        $metrics = P::all($scope, 2);
        self::assertCount(1, $metrics);
        self::assertSame('jobs.done', P::first((string) $metrics[0], 1));
        self::assertSame('1.29.0', P::first((string) P::first($scope, 1), 2));
    }

    public function testNothingIsSentForAnEmptyWindowOrWithoutADsn(): void
    {
        $this->exporter()->flush();
        $noDsn = $this->exporter([], false, false, 'not-a-dsn');
        $this->aggregator->counter('x', 1.0, [], true);
        $noDsn->flush();

        self::assertSame([], $this->requests);
        self::assertSame(0, $this->aggregator->seriesCount(), 'the window is gone even when nothing could be sent (no unbounded buffer)');
    }

    public function testPeakMemoryGaugeIsRecordedAtEveryExport(): void
    {
        $this->aggregator->counter('jobs.done', 1.0, [], true);
        $this->exporter([], false, true)->flush();

        self::assertCount(1, $this->requests);
        self::assertStringContainsString('process.memory.peak', (string) $this->requests[0]['options']['body']);
    }

    public function testAWindowWithNothingMeasuredIsNeverExportedJustForTheMemoryGauge(): void
    {
        $exporter = $this->exporter([], false, true);

        $exporter->flush();

        self::assertSame([], $this->requests, 'health probes and cache:clear never POST');
    }

    public function testAFailedExportPausesExportsForOneIntervalAcrossClassicProcesses(): void
    {
        $cache = new ArrayAdapter();
        $this->aggregator->counter('c', 1.0, [], true);
        $this->exporter([503], false, false, self::DSN, 'auto', $cache)->flush();
        self::assertCount(1, $this->requests, 'a 503 is sent exactly once (no retries)');

        // The next request is a new process: a new exporter sharing only the cache.
        $this->time += 5;
        $this->aggregator->counter('c', 1.0, [], true);
        $this->exporter([], false, false, self::DSN, 'auto', $cache)->flush();
        self::assertCount(1, $this->requests, 'inside the interval nothing is exported');
        self::assertSame(0, $this->aggregator->seriesCount(), 'the window is discarded, memory stays bounded');

        $cache->clear();
        $this->time += 61;
        $this->aggregator->counter('c', 1.0, [], true);
        $this->exporter([], false, false, self::DSN, 'auto', new ArrayAdapter())->flush();
        self::assertCount(2, $this->requests, 'after the interval exports resume');
    }

    public function testTheBackoffCanDifferFromTheInterval(): void
    {
        $exporter = $this->exporter([503], backoff: 200);
        $flush    = function (float $after) use ($exporter): int {
            $this->time += $after;
            $this->aggregator->counter('c', 1.0, [], true);
            $exporter->flush();

            return count($this->requests);
        };

        self::assertSame(1, $flush(0));
        self::assertSame(1, $flush(199), 'longer than the 60 s interval');
        self::assertSame(2, $flush(1));
    }

    public function testTheFirstExportIsDelayedByTheInjectedDelayThenFollowsTheInterval(): void
    {
        $exporter = $this->exporter(firstDelay: new FirstFlushDelay(static fn (int $min, int $max): int => 7));

        self::assertFalse($exporter->flushIfDue());
        $this->time += 6;
        self::assertFalse($exporter->flushIfDue());
        ++$this->time;
        self::assertTrue($exporter->flushIfDue());
        $this->time += 59;
        self::assertFalse($exporter->flushIfDue());
        ++$this->time;
        self::assertTrue($exporter->flushIfDue());
    }

    public function testWithoutADelayTheFirstExportWaitsOneInterval(): void
    {
        $exporter = $this->exporter();

        $this->time += 59;
        self::assertFalse($exporter->flushIfDue());
        ++$this->time;
        self::assertTrue($exporter->flushIfDue());
    }

    public function testThePauseIsPerBeaconTarget(): void
    {
        $cache = new ArrayAdapter();
        $this->aggregator->counter('c', 1.0, [], true);
        $this->exporter([503], false, false, self::DSN, 'auto', $cache)->flush();

        $this->aggregator->counter('c', 1.0, [], true);
        $this->exporter([], false, false, 'https://pubkey:secretkey@other.example.test/9', 'auto', $cache)->flush();

        self::assertCount(2, $this->requests, 'another host or project is not paused');
        foreach ($cache->getValues() as $key => $value) {
            self::assertStringNotContainsString('secretkey', (string) $key);
        }
    }

    public function testAPersistentProcessPausesInMemoryEvenWithoutACache(): void
    {
        $exporter = $this->exporter([503]);
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();
        $this->time += 10;
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();

        self::assertCount(1, $this->requests);

        $this->time += 60;
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();
        self::assertCount(2, $this->requests);
    }

    public function testAnAsyncFailureFoundAtCompletePausesToo(): void
    {
        $exporter = $this->exporter([500], true);
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();
        $exporter->complete();
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();

        self::assertCount(1, $this->requests);
    }

    public function testABrokenBackoffCacheNeverBreaksTheExport(): void
    {
        $broken = new class extends ArrayAdapter {
            public function hasItem(mixed $key): bool
            {
                throw new RuntimeException('cache down');
            }

            public function getItem(mixed $key): CacheItem
            {
                throw new RuntimeException('cache down');
            }
        };
        $this->aggregator->counter('c', 1.0, [], true);

        $this->exporter([503], false, false, self::DSN, 'auto', $broken)->flush();
        ++$this->time;
        $this->aggregator->counter('c', 1.0, [], true);
        $this->exporter([], false, false, self::DSN, 'auto', $broken)->flush();

        self::assertCount(2, $this->requests, 'a cache that fails reads as "not paused"');
    }

    public function testDroppedObservationsRideInTheFirstRequest(): void
    {
        $this->aggregator->counter('bad name', 1.0);
        $this->exporter()->flush();

        self::assertStringContainsString(MetricsExporter::DROPPED_METRIC, (string) $this->requests[0]['options']['body']);
    }

    public function testRequestsAreCappedAtFiveHundredTwelvePoints(): void
    {
        for ($i = 0; $i < 1100; ++$i) {
            $this->aggregator->counter('c', 1.0, ['i' => $i], true);
        }

        $this->exporter()->flush();

        self::assertCount(3, $this->requests);
        $counts = [];
        foreach ($this->requests as $request) {
            $scope    = (string) P::first((string) P::first((string) $request['options']['body'], 1), 2);
            $metric   = (string) P::all($scope, 2)[0];
            $counts[] = count(P::all((string) P::first($metric, 7), 1));
        }

        self::assertSame([512, 512, 76], $counts);
    }

    public function testAMissingVersionedRouteFallsBackToTheLegacyPathOnce(): void
    {
        $this->aggregator->counter('c', 1.0, [], true);

        $this->exporter([404, 202])->flush();

        self::assertSame('https://beacon.example.test/api/42/otlp/v1/metrics', $this->requests[1]['url']);
        self::assertCount(2, $this->requests);
        self::assertSame([], $this->logger->records);
    }

    public function testAFailedLegacyFallbackIsLogged(): void
    {
        $this->aggregator->counter('c', 1.0, [], true);

        $this->exporter([404, 500])->flush();

        self::assertSame(['Beacon metrics export failed.'], $this->logger->messages('warning'));
    }

    public function testRejectedExportIsLoggedOncePerIntervalWithoutSecrets(): void
    {
        $exporter = $this->exporter([503, 503, 503]);
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();

        self::assertCount(1, $this->logger->records);
        self::assertSame(['reason' => 'HTTP 503'], $this->logger->records[0]['context']);

        $this->time += 61;
        $this->aggregator->counter('c', 1.0, [], true);
        $exporter->flush();

        self::assertCount(2, $this->logger->records);
        $dump = json_encode($this->logger->records);
        self::assertIsString($dump);
        self::assertStringNotContainsString('secretkey', $dump);
    }

    public function testTransportFailureNeverThrows(): void
    {
        $this->aggregator->counter('c', 1.0, [], true);

        $this->exporter([new RuntimeException('boom')])->flush();

        self::assertSame('RuntimeException', $this->logger->records[0]['context']['reason']);
    }

    public function testErrorWhileReadingTheStatusIsLoggedWithTheClassOnly(): void
    {
        $this->aggregator->counter('c', 1.0, [], true);

        $this->exporter(['error'])->flush();

        self::assertSame(['reason' => TransportException::class], $this->logger->records[0]['context']);
        self::assertStringNotContainsString('secretkey', (string) json_encode($this->logger->records));
    }

    public function testFailureWithoutALoggerIsSilent(): void
    {
        $client   = new MockHttpClient(new MockResponse('', ['http_code' => 500]));
        $exporter = new MetricsExporter($this->aggregator, new MetricsDsnSource(new BeaconDsnParser(), self::DSN), $client, new IngestPathResolver('legacy'), now: fn (): float => $this->time);
        $this->aggregator->counter('c', 1.0, [], true);

        $exporter->flush();

        self::assertSame(0, $this->aggregator->seriesCount());
    }

    public function testAsyncExportStartsRequestsAndCompleteReadsTheirStatus(): void
    {
        $exporter = $this->exporter([500], true);
        $this->aggregator->counter('c', 1.0, [], true);

        $exporter->flush();
        self::assertSame([], $this->logger->records, 'status not read yet');

        $exporter->complete();
        self::assertCount(1, $this->logger->records);

        $exporter->complete();
        self::assertCount(1, $this->logger->records, 'complete() is idempotent');
    }

    public function testAsyncKeepsAtMostEightRequestsInFlight(): void
    {
        for ($i = 0; $i < 512 * 9; ++$i) {
            $this->aggregator->counter('c', 1.0, ['i' => $i], true);
        }

        $exporter = $this->exporter(array_fill(0, 9, 500), true);
        $exporter->flush();

        self::assertCount(9, $this->requests);
        self::assertCount(1, $this->logger->records, 'the oldest was finished early, and logged once');
        $exporter->complete();
    }

    public function testFlushIfDueRespectsTheInterval(): void
    {
        $exporter = $this->exporter();
        $this->aggregator->counter('c', 1.0, [], true);

        self::assertFalse($exporter->flushIfDue());
        $this->time += 60;
        self::assertTrue($exporter->flushIfDue());
        self::assertFalse($exporter->flushIfDue());
        self::assertCount(1, $this->requests);
    }

    public function testShutdownFlushesAndCompletes(): void
    {
        $exporter = $this->exporter([500], true);
        $this->aggregator->counter('c', 1.0, [], true);

        self::assertTrue($exporter->armShutdown());
        self::assertFalse($exporter->armShutdown());
        $exporter->shutdown();

        self::assertCount(1, $this->requests);
        self::assertCount(1, $this->logger->records);
    }

    public function testDsnSourceFollowsTheResolverWhenThereIsOne(): void
    {
        $resolver = new BeaconCredentialsResolver(new BeaconDsnParser(), self::DSN);
        $source   = new MetricsDsnSource(new BeaconDsnParser(), '', $resolver);

        self::assertSame('beacon.example.test', $source->current()?->getHost());
    }

    public function testDsnSourceParsesTheConfiguredDsnOnce(): void
    {
        $source = new MetricsDsnSource(new BeaconDsnParser(), ' ' . self::DSN . ' ');

        self::assertSame($source->current(), $source->current());
        self::assertNull((new MetricsDsnSource(new BeaconDsnParser(), 'nope'))->current());
        self::assertTrue(str_contains((string) $source->current()?->getOrigin(), 'beacon.example.test'));
    }
}
