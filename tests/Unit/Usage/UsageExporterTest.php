<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use DateTimeImmutable;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Metrics\FirstFlushDelay;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\Usage\BeaconUsageRules;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_shift;
use function count;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function gmdate;
use function gzdecode;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function json_decode;
use function print_r;
use function str_contains;

use const JSON_THROW_ON_ERROR;

#[CoversClass(UsageExporter::class)]
final class UsageExporterTest extends TestCase
{
    private const DSN = 'https://pubkey:secretkey@beacon.example.test/42';

    /** 2026-12-21T10:00:00Z */
    private const HOUR = 1797847200;

    private float $time = self::HOUR + 600.0;

    /** @var list<array{method: string, url: string, options: array<string, mixed>}> */
    private array $requests = [];

    private UsageAggregator $aggregator;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->aggregator = new UsageAggregator(UsageAggregator::MAX_ROUTES, UsageAggregator::MAX_TOKENS, fn (): float => $this->time);
        $this->logger     = new ArrayLogger();
    }

    /**
     * @param list<array{0: int, 1: array<string, string>, 2?: string}|int|string> $answers status, 'error', or [status, headers, body]
     */
    private function exporter(array $answers = [], ?CacheItemPoolInterface $cache = null, string $dsn = self::DSN, string $deploy = 'app|1.0', bool $gzip = true, ?FirstFlushDelay $firstDelay = null): UsageExporter
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$answers): MockResponse {
            $this->requests[] = ['method' => $method, 'url' => $url, 'options' => $options];
            $next             = array_shift($answers) ?? 200;
            if ($next === 'error') {
                return new MockResponse('', ['error' => 'connection refused: pubkey:secretkey']);
            }

            if (is_array($next)) {
                return new MockResponse($next[2] ?? '', ['http_code' => $next[0], 'response_headers' => $next[1]]);
            }

            return new MockResponse('{"accepted":1,"duplicate":false}', ['http_code' => $next]);
        });

        return new UsageExporter(
            $this->aggregator,
            new MetricsDsnSource(new BeaconDsnParser(), $dsn),
            $client,
            new UsageBatchEncoder(),
            300,
            2.0,
            true,
            $this->logger,
            'beacon-bundle/1.30.0',
            fn (): float => $this->time,
            $cache,
            $deploy,
            $gzip,
            firstDelay: $firstDelay,
        );
    }

    public function testTheFirstExportOfAPersistentProcessUsesTheInjectedDelay(): void
    {
        $exporter = $this->exporter(firstDelay: new FirstFlushDelay(static fn (int $min, int $max): int => 40));

        $this->time += 39;
        self::assertFalse($exporter->flushIfDue());
        ++$this->time;
        self::assertTrue($exporter->flushIfDue());
        $this->time += 299;
        self::assertFalse($exporter->flushIfDue());
    }

    private function hit(string $route = 'invoice_show', int $status = 200, ?string $person = 'alice'): void
    {
        $this->aggregator->record($route, $status, $person === null ? null : hash('sha256', $person, true));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $index): array
    {
        $options = $this->requests[$index]['options'];
        $body    = (string) $options['body'];
        if (str_contains(implode("\n", $options['headers']), 'Content-Encoding: gzip')) {
            $body = (string) gzdecode($body);
        }

        BeaconUsageRules::check($body, new DateTimeImmutable('@' . (int) $this->time));
        /** @var array<string, mixed> $payload */
        $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);

        return $payload;
    }

    private function batchId(int $index): string
    {
        return (string) $this->payload($index)['batch_id'];
    }

    public function testFlushPostsTheBatchToTheUsageRoute(): void
    {
        $exporter = $this->exporter();
        $this->hit();
        $this->hit('invoice_show', 404, null);

        $exporter->flush();

        self::assertCount(1, $this->requests);
        $request = $this->requests[0];
        self::assertSame('POST', $request['method']);
        self::assertSame('https://beacon.example.test/api/ingest/v1/42/usage', $request['url']);
        $headers = implode("\n", $request['options']['headers']);
        self::assertStringContainsString('Content-Type: application/json', $headers);
        self::assertStringContainsString('X-Beacon-Auth: Beacon beacon_key=pubkey, beacon_secret=secretkey', $headers);
        self::assertStringContainsString('User-Agent: beacon-bundle/1.30.0', $headers);
        self::assertStringNotContainsString('Content-Encoding', $headers, 'small bodies are sent as they are');
        self::assertSame(0, $request['options']['max_redirects']);
        self::assertStringNotContainsString('secretkey', $request['url']);

        $payload = $this->payload(0);
        self::assertSame(1, $payload['version']);
        self::assertSame([['hour' => gmdate('Y-m-d\TH:00:00\Z', self::HOUR), 'routes' => [[
            'route'        => 'invoice_show',
            'ok'           => 1,
            'client_error' => 1,
            'server_error' => 0,
            'people'       => [UsageBatchEncoder::token(hash('sha256', 'alice', true))],
        ]]]], $payload['hours']);
        self::assertSame(['requests' => 0, 'tokens' => 0], $payload['dropped']);
        self::assertTrue($this->aggregator->isEmpty());
        self::assertSame(0, $exporter->pendingBatches());
        self::assertSame([], $this->logger->records);
    }

    public function testLargeBodiesAreGzipped(): void
    {
        for ($i = 0; $i < 100; ++$i) {
            $this->hit('route_' . $i, 200, 'person-' . $i);
        }

        $this->exporter()->flush();
        $this->exporter([], null, self::DSN, 'app|1.0', false)->flush();
        $this->hit();
        $this->exporter([], null, self::DSN, 'app|1.0', false)->flush();

        self::assertStringContainsString('Content-Encoding: gzip', implode("\n", $this->requests[0]['options']['headers']));
        self::assertCount(100, $this->payload(0)['hours'][0]['routes']);
        self::assertStringNotContainsString('Content-Encoding', implode("\n", $this->requests[1]['options']['headers']), 'gzip can be turned off');
    }

    public function testNothingIsSentForAnEmptyWindowOrWithoutADsn(): void
    {
        $this->exporter()->flush();
        $this->hit();
        $this->exporter([], null, 'not-a-dsn')->flush();

        self::assertSame([], $this->requests);
        self::assertTrue($this->aggregator->isEmpty(), 'without a DSN the counts are dropped (no unbounded buffer)');
    }

    public function testFlushIfDueWaitsForTheInterval(): void
    {
        $exporter = $this->exporter();
        $this->hit();

        self::assertFalse($exporter->flushIfDue());
        $this->time += 299;
        self::assertFalse($exporter->flushIfDue());
        ++$this->time;
        self::assertTrue($exporter->flushIfDue());
        self::assertCount(1, $this->requests);
    }

    public function testA429KeepsTheBatchAndItsIdUntilRetryAfter(): void
    {
        $exporter = $this->exporter([[429, ['Retry-After' => '120']], 200, 200]);
        $this->hit();
        $exporter->flush();
        self::assertSame(1, $exporter->pendingBatches());
        $first = $this->batchId(0);
        $body  = (string) $this->requests[0]['options']['body'];

        $this->hit('home');
        $this->time += 119;
        $exporter->flush();
        self::assertCount(1, $this->requests, 'nothing during Retry-After');

        ++$this->time;
        $exporter->flush();
        self::assertCount(3, $this->requests);
        self::assertSame($first, $this->batchId(1), 'the retry keeps the batch id');
        self::assertSame($body, (string) $this->requests[1]['options']['body']);
        self::assertNotSame($first, $this->batchId(2), 'what was counted meanwhile is a new batch');
        self::assertSame('home', $this->payload(2)['hours'][0]['routes'][0]['route']);
        self::assertSame(0, $exporter->pendingBatches());
        self::assertSame(['HTTP 429'], array_column(array_column($this->logger->records, 'context'), 'reason'));
    }

    public function testRetryAfterAsADateOrUnreadable(): void
    {
        $zone = date_default_timezone_get();
        // @phpstan-ignore frankenphp.worker.noDateDefaultTimezoneSet (test only: an HTTP date is GMT whatever the PHP zone)
        date_default_timezone_set('America/New_York');

        try {
            $exporter = $this->exporter([[429, ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', (int) $this->time + 60)]], 200]);
            $this->hit();
            $exporter->flush();
            $this->time += 59;
            $exporter->flush();
            self::assertCount(1, $this->requests);
            ++$this->time;
            $exporter->flush();
            self::assertCount(2, $this->requests);
        } finally {
            // @phpstan-ignore frankenphp.worker.noDateDefaultTimezoneSet (test only: restores the zone)
            date_default_timezone_set($zone);
        }

        $other = $this->exporter([[429, ['Retry-After' => 'soon']], 200]);
        $this->hit();
        $other->flush();
        $this->time += 299;
        $other->flush();
        self::assertCount(3, $this->requests, 'an unreadable Retry-After waits five minutes');
        ++$this->time;
        $other->flush();
        self::assertCount(4, $this->requests);

        $long = $this->exporter([[429, ['Retry-After' => '999999']], 200]);
        $this->hit();
        $long->flush();
        $this->time += UsageExporter::MAX_RETRY_AFTER;
        $long->flush();
        self::assertCount(6, $this->requests, 'Retry-After is capped at one hour');
    }

    public function testServerErrorsAreRetriedWithTheSameIdAndBackOffThenDropped(): void
    {
        $exporter = $this->exporter([503, 'error', 500, 200]);
        $this->hit();

        $exporter->flush();
        $this->time += 300;
        $exporter->flush();
        self::assertCount(2, $this->requests, 'second attempt after one interval');
        $this->time += 599;
        $exporter->flush();
        self::assertCount(2, $this->requests, 'third attempt only after two intervals');
        ++$this->time;
        $exporter->flush();
        self::assertCount(3, $this->requests);
        $this->time += 3600;
        $exporter->flush();

        self::assertCount(3, $this->requests, 'never in a loop: at most three attempts, then dropped');
        self::assertSame($this->batchId(0), $this->batchId(1));
        self::assertSame($this->batchId(0), $this->batchId(2));
        self::assertSame(0, $exporter->pendingBatches());
        $logs = print_r($this->logger->records, true);
        self::assertStringContainsString('HTTP 503', $logs);
        self::assertStringContainsString('TransportException', $logs);
        self::assertStringNotContainsString('secretkey', $logs);
        self::assertStringNotContainsString('beacon.example.test', $logs);
    }

    public function testA401DropsEverythingAndPausesForAnHour(): void
    {
        foreach ([401 => 'Usage feature is off', 403 => 'ingest disabled'] as $status => $reason) {
            $this->requests = [];
            $exporter       = $this->exporter([$status, 200]);
            $this->hit();
            $exporter->flush();
            self::assertSame(0, $exporter->pendingBatches());

            $this->hit('counted_during_the_pause');
            $this->time += UsageExporter::STOP_SHORT_SECONDS - 1;
            $exporter->flush();
            self::assertCount(1, $this->requests);
            self::assertTrue($this->aggregator->isEmpty(), 'Beacon would refuse what is counted during the pause: dropped');

            ++$this->time;
            $exporter->flush();
            self::assertCount(1, $this->requests, 'nothing kept for after the pause');
            $this->hit('home');
            $exporter->flush();
            self::assertCount(2, $this->requests);
            self::assertSame('home', $this->payload(1)['hours'][0]['routes'][0]['route']);
            self::assertStringContainsString($reason, print_r($this->logger->records, true));
            $this->time += 3600;
        }
    }

    public function testA404Or405PausesForADay(): void
    {
        foreach ([404, 405] as $status) {
            $this->requests = [];
            $exporter       = $this->exporter([$status, 200]);
            $this->hit();
            $exporter->flush();
            $this->time += UsageExporter::STOP_LONG_SECONDS - 1;
            $this->hit();
            $exporter->flush();
            self::assertCount(1, $this->requests);
            ++$this->time;
            $this->hit();
            $exporter->flush();
            self::assertCount(2, $this->requests);
        }

        self::assertStringContainsString('Beacon older than 1.219', print_r($this->logger->records, true));
    }

    public function testThePauseIsSharedThroughTheCachePerTargetAndDeploy(): void
    {
        $cache = new ArrayAdapter();
        $this->hit();
        $this->exporter([401], $cache)->flush();

        $this->hit();
        $this->exporter([], $cache)->flush();
        self::assertCount(1, $this->requests, 'another process of the same deploy waits too');

        $this->hit();
        $this->exporter([], $cache, self::DSN, 'app|1.1')->flush();
        self::assertCount(2, $this->requests, 'a new deploy starts again');

        $this->hit();
        $this->exporter([], $cache, 'https://pubkey:secretkey@beacon.example.test/43')->flush();
        self::assertCount(3, $this->requests, 'another project is not paused');
    }

    public function testABrokenCacheNeverBreaksTheExport(): void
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

        $exporter = $this->exporter([500, 200], $broken);
        $this->hit();
        $exporter->flush();
        $exporter->flush();
        self::assertCount(1, $this->requests, 'the in-memory pause still applies');
        $this->time += 300;
        $exporter->flush();
        self::assertCount(2, $this->requests);
    }

    public function testA413Or422DropsTheBatchNeverRetriedOrSplitAndLogsTheStatusOncePerHour(): void
    {
        $exporter = $this->exporter([413, [422, [], 'invalid usage payload: alice@example.test'], 413, 200]);
        for ($i = 0; $i < 40; ++$i) {
            $this->hit('route_' . $i, 200, 'p' . $i);
        }

        $exporter->flush();
        self::assertSame(0, $exporter->pendingBatches(), 'a 413 is never retried or split');
        $this->hit();
        $exporter->flush();
        $this->time += UsageExporter::REFUSED_LOG_SECONDS - 1;
        $this->hit();
        $exporter->flush();
        self::assertCount(3, $this->requests, 'each refused batch was sent once');
        self::assertNotSame($this->batchId(0), $this->batchId(2));

        ++$this->time;
        $this->hit();
        $exporter->flush();
        $reasons = array_column(array_column($this->logger->records, 'context'), 'reason');
        self::assertSame(['HTTP 413', 'HTTP 422'], $reasons, 'once per hour per status, the status only (never Beacon\'s text)');
        self::assertCount(4, $this->requests);
    }

    public function testTheRefusedLogIsSharedAcrossProcessesThroughTheCache(): void
    {
        $cache = new ArrayAdapter();
        $this->hit();
        $this->exporter([413], $cache)->flush();
        $this->hit();
        $this->exporter([413], $cache)->flush();

        self::assertCount(2, $this->requests);
        self::assertCount(1, $this->logger->records, 'a second process within the hour stays silent');
    }

    public function testTheLogThrottleIsBounded(): void
    {
        $statuses = [];
        for ($status = 400; count($statuses) < 33; ++$status) {
            if (!in_array($status, [401, 403, 404, 405, 408, 429], true)) {
                $statuses[] = $status;
            }
        }

        $exporter = $this->exporter([...$statuses, 400]);
        for ($i = 0; $i < 34; ++$i) {
            $this->hit();
            $exporter->flush();
        }

        self::assertCount(34, $this->logger->records, 'at most 32 reasons are remembered; then the throttle starts again');
    }

    public function testA400IsDroppedAndTheNextBatchStillGoes(): void
    {
        $exporter = $this->exporter([413, 400, 200]);
        for ($i = 0; $i < 40; ++$i) {
            $this->hit('route_' . $i, 200, 'p' . $i);
        }

        $exporter->flush();
        $parts = $exporter->pendingBatches();
        $exporter->flush();
        self::assertCount(1 + $parts, $this->requests, 'after the 400 the other parts are still sent');
        self::assertSame(0, $exporter->pendingBatches());
    }

    public function testABatchThatGrewTooOldIsDropped(): void
    {
        $exporter = $this->exporter([[429, ['Retry-After' => '3600']], 200]);
        $this->hit();
        $exporter->flush();

        // Paused again and again (e.g. the cache item of another process) until the hour is too old for Beacon.
        $this->time += (UsageExporter::MAX_AGE_HOURS + 1) * 3600;
        $this->hit('home');
        $exporter->flush();

        self::assertCount(2, $this->requests);
        self::assertSame('home', $this->payload(1)['hours'][0]['routes'][0]['route']);
        self::assertStringContainsString('batch older than 47 hours', print_r($this->logger->records, true));
    }

    public function testShutdownFlushesAndIsArmedOnce(): void
    {
        $exporter = $this->exporter();
        self::assertTrue($exporter->armShutdown());
        self::assertFalse($exporter->armShutdown());
        $this->hit();
        $exporter->complete();
        self::assertSame([], $this->requests);
        $exporter->shutdown();
        self::assertCount(1, $this->requests);
        self::assertSame(['pending_batches' => 0], $exporter->__debugInfo());
    }

    public function testSeveralWorkersSendTheirOwnBatches(): void
    {
        $first = $this->exporter();
        $this->hit();
        $first->flush();

        $this->aggregator = new UsageAggregator(UsageAggregator::MAX_ROUTES, UsageAggregator::MAX_TOKENS, fn (): float => $this->time);
        $second           = $this->exporter();
        $this->hit();
        $second->flush();

        self::assertCount(2, $this->requests);
        self::assertNotSame($this->batchId(0), $this->batchId(1), 'each process its own batch id; Beacon adds them up');
        self::assertSame($this->payload(0)['hours'], $this->payload(1)['hours']);
    }

    public function testAnEncodingErrorIsLoggedNotThrown(): void
    {
        $encoder  = new UsageBatchEncoder(static fn (): string => throw new RuntimeException('no randomness'));
        $exporter = new UsageExporter($this->aggregator, new MetricsDsnSource(new BeaconDsnParser(), self::DSN), new MockHttpClient(), $encoder, 300, 2.0, true, $this->logger, null, fn (): float => $this->time);
        $this->hit();

        $exporter->flush();

        self::assertSame(['RuntimeException'], array_column(array_column($this->logger->records, 'context'), 'reason'));
    }
}
