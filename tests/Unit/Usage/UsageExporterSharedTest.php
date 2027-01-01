<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use Closure;
use DateTimeImmutable;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\Usage\BeaconUsageRules;
use Nowo\BeaconBundle\Usage\Spool\FileUsageSpool;
use Nowo\BeaconBundle\Usage\Spool\UsageSpoolFactory;
use Nowo\BeaconBundle\Usage\Spool\UsageSpoolInterface;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageExporter;
use Nowo\BeaconBundle\Usage\UsageKey;
use Nowo\BeaconBundle\Usage\UsageWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function array_column;
use function array_map;
use function array_shift;
use function bin2hex;
use function glob;
use function hash;
use function in_array;
use function is_dir;
use function json_decode;
use function random_bytes;
use function rmdir;
use function sprintf;
use function sys_get_temp_dir;
use function unlink;

use const JSON_THROW_ON_ERROR;

/**
 * Classic processes (PHP-FPM): every request is a new exporter and aggregator over one shared store.
 */
#[CoversClass(UsageExporter::class)]
final class UsageExporterSharedTest extends TestCase
{
    private const DSN = 'https://pubkey:secretkey@beacon.example.test/42';

    /** 2026-12-21T10:00:00Z */
    private const HOUR = 1797847200;

    private float $time = self::HOUR + 600.0;

    /** @var list<string> bodies sent */
    private array $sent = [];

    /** @var list<int|string> */
    private array $answers = [];

    private string $base;

    private ArrayAdapter $cache;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/nowo-beacon-shared-' . bin2hex(random_bytes(6));
        $parameters = array_map(static fn (ReflectionParameter $parameter): string => $parameter->getName(), (new ReflectionMethod(ArrayAdapter::class, '__construct'))->getParameters());
        if (!in_array('clock', $parameters, true)) {
            self::markTestSkipped('ArrayAdapter takes a clock since symfony/cache 7.2.');
        }

        // The shared pause item expires on the test clock.
        $this->cache = new ArrayAdapter(clock: new class($this->time) implements ClockInterface {
            public function __construct(private float &$time)
            {
            }

            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('@' . sprintf('%.6F', $this->time));
            }
        });
        $this->logger = new ArrayLogger();
    }

    protected function tearDown(): void
    {
        foreach ([...(glob($this->base . '/*/*') ?: []), ...(glob($this->base . '/*/.tmp-*') ?: [])] as $file) {
            unlink($file);
        }

        foreach (glob($this->base . '/*') ?: [] as $dir) {
            rmdir($dir);
        }

        if (is_dir($this->base)) {
            rmdir($this->base);
        }
    }

    /**
     * One FPM request: a fresh aggregator and exporter over the shared store; `$hits` routes are counted, then the
     * listener's terminate runs flush().
     *
     * @param list<array{0: string, 1: int, 2?: string}> $hits route, status, person
     */
    private function request(array $hits, ?UsageSpoolInterface $spool = null, string $dsn = self::DSN): UsageExporter
    {
        $aggregator = new UsageAggregator(UsageAggregator::MAX_ROUTES, UsageAggregator::MAX_TOKENS, fn (): float => $this->time);
        foreach ($hits as $hit) {
            $aggregator->record($hit[0], $hit[1], isset($hit[2]) ? hash('sha256', $hit[2], true) : null);
        }

        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = (string) $options['body'];
            $next         = array_shift($this->answers) ?? 200;

            return $next === 'error' ? new MockResponse('', ['error' => 'down']) : new MockResponse('{}', ['http_code' => $next]);
        });
        $exporter = new UsageExporter($aggregator, new MetricsDsnSource(new BeaconDsnParser(), $dsn), $client, new UsageBatchEncoder(), 300, 1.0, true, $this->logger, 'beacon-bundle/1.30.0', fn (): float => $this->time, $this->cache, 'app|1.0', false, $spool ?? new FileUsageSpool($this->base, 'counts'), 60);
        $exporter->flush();
        $exporter->complete();

        return $exporter;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(int $index): array
    {
        BeaconUsageRules::check($this->sent[$index], new DateTimeImmutable('@' . (int) $this->time));
        /** @var array<string, mixed> $payload */
        $payload = json_decode($this->sent[$index], true, 8, JSON_THROW_ON_ERROR);

        return $payload;
    }

    public function testAHostSendsAtMostOncePerMinIntervalWithEveryProcessCounts(): void
    {
        $this->request([['home', 200, 'alice']]);
        self::assertCount(1, $this->sent, 'the first request after the interval sends');

        for ($i = 0; $i < 20; ++$i) {
            $this->time += 2;
            $this->request([['home', 200, 'p' . $i], ['home', 500]]);
        }

        self::assertCount(1, $this->sent, 'one POST per min_interval, not one per request');
        $this->time += 20;
        $this->request([]);
        self::assertCount(2, $this->sent);
        $routes = $this->payload(1)['hours'][0]['routes'];
        self::assertSame(20, $routes[0]['ok']);
        self::assertSame(20, $routes[0]['server_error']);
        self::assertCount(20, $routes[0]['people']);
    }

    public function testARetryKeepsTheSameBatchIdAcrossProcessesThenGivesUp(): void
    {
        $this->answers = [503, 'error', 500];
        $this->request([['home', 200, 'alice']]);
        $this->time += 59;
        $this->request([['other', 200]]);
        self::assertCount(1, $this->sent, 'paused one interval after a 503');
        ++$this->time;
        $this->request([]);
        self::assertCount(2, $this->sent);
        $this->time += 119;
        $this->request([]);
        self::assertCount(2, $this->sent, 'then two intervals');
        ++$this->time;
        $this->request([]);
        self::assertCount(3, $this->sent, 'the third attempt fails: the batch is dropped');
        $this->time += 180;
        $this->request([]);
        self::assertCount(4, $this->sent, 'what was counted meanwhile goes after the pause');

        $id = $this->payload(0)['batch_id'];
        self::assertSame($id, $this->payload(1)['batch_id'], 'another process retries with the same batch id');
        self::assertSame($id, $this->payload(2)['batch_id']);
        self::assertNotSame($id, $this->payload(3)['batch_id']);
        self::assertSame('other', $this->payload(3)['hours'][0]['routes'][0]['route']);
    }

    public function testAMonthChangeKeepsUnsentCountsAndHeldBatches(): void
    {
        $this->time    = 1798761540.0; // 2026-12-31T23:59:00Z
        $spool         = fn (): UsageSpoolInterface => UsageSpoolFactory::create('file', $this->base, new UsageKey('test-only-usage-key-0123456789-fake-ABCDEF', null, null, new MetricsDsnSource(new BeaconDsnParser(), self::DSN), UsageKey::PERIOD_MONTH, fn (): float => $this->time), 2000, 20000);
        $this->answers = [503];
        $this->request([['home', 200, 'alice']], $spool());
        $this->time += 30;
        $this->request([['other', 200]], $spool());
        self::assertCount(1, $this->sent, 'held for a retry, other counts unsent');

        $this->time += 90; // 2027-01-01T00:01:00Z
        $this->request([], $spool());
        $this->time += 60;
        $this->request([], $spool());

        self::assertCount(3, $this->sent);
        self::assertSame($this->payload(0)['batch_id'], $this->payload(1)['batch_id'], 'the held batch is resent in January (ZOQ-L2)');
        self::assertSame('other', $this->payload(2)['hours'][0]['routes'][0]['route'], 'December counts not yet sent are not lost');
    }

    public function testDuringAStopPauseNothingIsKept(): void
    {
        $this->answers = [401];
        $this->request([['home', 200, 'alice']]);
        $this->time += 30;
        $this->request([['home', 200, 'bob']]);
        $this->time += 60;
        $this->request([['home', 200, 'carol']]);
        self::assertSame([], glob($this->base . '/counts/spool.log') ?: [], 'Beacon refuses it: no token is stored during the pause');
        $this->time += 3600;
        $this->request([['after', 200]]);

        self::assertCount(2, $this->sent);
        self::assertSame('after', $this->payload(1)['hours'][0]['routes'][0]['route']);
        self::assertSame(['HTTP 401 (wrong key, or the project\'s Usage feature is off): paused for one hour'], array_column(array_column($this->logger->records, 'context'), 'reason'));
    }

    public function testARefusedBatchIsLoggedOncePerHourAcrossProcesses(): void
    {
        $this->answers = [422, 422];
        $this->request([['home', 200]]);
        $this->time += 60;
        $this->request([['home', 200]]);

        self::assertCount(2, $this->sent);
        self::assertSame(['HTTP 422'], array_column(array_column($this->logger->records, 'context'), 'reason'));
    }

    public function testAProcessThatCannotLockLeavesTheFlushToTheHolder(): void
    {
        $holder = new FileUsageSpool($this->base, 'counts');
        $holder->push(new UsageWindow([self::HOUR => ['home' => [1, 0, 0, []]]], 0, 0));
        self::assertTrue($holder->lock());
        $this->request([['home', 200]]);
        self::assertSame([], $this->sent);
        $holder->unlock();

        $this->request([]);
        self::assertSame(2, $this->payload(0)['hours'][0]['routes'][0]['ok']);
    }

    public function testWithoutADsnOrInAPersistentProcessTheStoreIsNotUsed(): void
    {
        $this->request([['home', 200]], dsn: '');
        self::assertSame([], glob($this->base . '/*') ?: []);

        $aggregator = new UsageAggregator(now: fn (): float => $this->time);
        $aggregator->record('home', 200, null);
        $spool = new class implements UsageSpoolInterface {
            public function push(UsageWindow $window): void
            {
                throw new RuntimeException('a persistent process never touches the store');
            }

            public function due(float $now, int $interval): bool
            {
                throw new RuntimeException('a persistent process never touches the store');
            }

            public function lock(): bool
            {
                throw new RuntimeException('a persistent process never touches the store');
            }

            public function unlock(): void
            {
            }

            public function claim(Closure $encode): array
            {
                return [];
            }

            public function saveOutbox(array $batches): void
            {
            }

            public function flushed(float $now): void
            {
            }
        };
        $exporter = new UsageExporter($aggregator, new MetricsDsnSource(new BeaconDsnParser(), self::DSN), new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->sent[] = (string) $options['body'];

            return new MockResponse('{}');
        }), now: fn (): float => $this->time, spool: $spool);
        self::assertTrue($exporter->armShutdown());
        $exporter->flush();
        self::assertCount(1, $this->sent, 'in memory, as in 1.29');
        self::assertSame([], $this->logger->records);
    }

    public function testAStoreThatThrowsIsLoggedNeverThrown(): void
    {
        $spool = new class implements UsageSpoolInterface {
            public function push(UsageWindow $window): void
            {
            }

            public function due(float $now, int $interval): bool
            {
                return true;
            }

            public function lock(): bool
            {
                return true;
            }

            public function unlock(): void
            {
            }

            public function claim(Closure $encode): array
            {
                throw new RuntimeException('broken store');
            }

            public function saveOutbox(array $batches): void
            {
            }

            public function flushed(float $now): void
            {
            }
        };
        $this->request([['home', 200]], $spool);

        self::assertSame(['RuntimeException'], array_column(array_column($this->logger->records, 'context'), 'reason'));
    }
}
