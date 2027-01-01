<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Envelope;

use Closure;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Metrics\MetricPoint;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\AbstractLogger;
use ReflectionProperty;
use RuntimeException;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\CacheItem;

use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function gmdate;
use function json_encode;
use function preg_match;
use function serialize;
use function str_ends_with;
use function strval;

#[CoversClass(EnvelopePause::class)]
final class EnvelopePauseTest extends TestCase
{
    private float $time = 1_800_000_000.0;

    private ArrayAdapter $cache;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->cache  = new ArrayAdapter();
        $this->logger = new ArrayLogger();
    }

    private function pause(CacheItemPoolInterface|Closure|null $cache = null): EnvelopePause
    {
        return new EnvelopePause($cache ?? $this->cache, $this->logger, fn (): float => $this->time);
    }

    private static function dsn(string $dsn = 'https://pubkey:fixture-secret@beacon.example.test/5'): BeaconDsn
    {
        return (new BeaconDsnParser())->parse($dsn);
    }

    private static function header(?string $value): Closure
    {
        return static fn (): ?string => $value;
    }

    /**
     * Seconds until Envelopes go through again.
     */
    private function left(EnvelopePause $pause): int
    {
        $start = $this->time;
        while ($pause->drops(self::dsn())) {
            ++$this->time;
        }

        $seconds    = (int) ($this->time - $start);
        $this->time = $start;
        // The last call claimed the probe: forget it, as the tests move the clock back.
        foreach (array_keys($this->cache->getValues()) as $key) {
            if (str_ends_with((string) $key, '_probe')) {
                $this->cache->deleteItem((string) $key);
            }
        }

        return $seconds;
    }

    public function testThePauseGrowsUpToTheCapAndStartsAgainAfterAnAcceptedEnvelope(): void
    {
        $pause = $this->pause();
        self::assertFalse($pause->drops(self::dsn()));

        $lengths = [];
        for ($i = 0; $i < 7; ++$i) {
            $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
            $lengths[] = $left = $this->left($pause);
            $this->time += $left;
        }

        self::assertSame([10, 20, 40, 80, 160, 300, 300], $lengths);

        $pause->answered(self::dsn(), 202, self::header(null));
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(10, $this->left($pause));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function statuses(): iterable
    {
        yield '429' => [429, true];

        foreach ([408, 500, 501, 502, 503, 504, 507, 599, 200, 202, 302, 400, 401, 403, 404, 405, 413, 422] as $status) {
            yield (string) $status => [$status, false];
        }
    }

    #[DataProvider('statuses')]
    public function testOnlyA429PausesAtOnce(int $status, bool $pauses): void
    {
        $pause = $this->pause();
        $pause->answered(self::dsn(), $status, self::header(null));

        self::assertSame($pauses, $pause->drops(self::dsn()));
    }

    private function failTimes(EnvelopePause $pause, int $times, int $status = 500): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $pause->answered(self::dsn(), $status, self::header(null));
        }
    }

    public function testDoubtfulFailuresPauseAfterThreeInARowInAllProcessesTogether(): void
    {
        $this->failTimes($this->pause(), 1);
        $this->failTimes($this->pause(), 1, 507);
        self::assertFalse($this->pause()->drops(self::dsn()));

        $this->pause()->failed(self::dsn(), 'TimeoutException', atOnce: false);
        self::assertSame(10, $this->left($this->pause()));

        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()));
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        $this->failTimes($this->pause(), 2);
        self::assertFalse($this->pause()->drops(self::dsn()), 'after a pause the count starts again');
        $this->failTimes($this->pause(), 1);
        self::assertSame(10, $this->left($this->pause()), 'the probe forgot the growth');
    }

    public function testAfterThePauseOneEnvelopeProbesAndItsSuccessEndsThePause(): void
    {
        $this->failTimes($this->pause(), 3, 503);
        $this->time += 10;

        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()), 'one process probes');
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()), 'the others are still dropped');
        self::assertTrue($this->pause()->drops(self::dsn()));
        $this->time += 5;
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()), 'while the probe runs');

        $this->pause()->answered(self::dsn(), 202, self::header(null));
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()));
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()));
        self::assertFalse($this->pause()->isCounting(self::dsn()), 'the count is 0');
        self::assertSame(['dropped' => 3, 'project_id' => '5', 'nowo_beacon_transport' => true], $this->logger->records[1]['context']);
        self::assertNull($this->cache->getValues()[$this->stateKey()] ?? null, 'the state is gone');

        $this->failTimes($this->pause(), 3, 502);
        self::assertSame(10, $this->left($this->pause()));
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function probeFailures(): iterable
    {
        foreach ([408, 500, 502, 503, 504, 429] as $status) {
            yield (string) $status => [$status];
        }

        yield 'refused' => [null];
    }

    #[DataProvider('probeFailures')]
    public function testAFailedProbeStartsTheNextPauseAtOnceTwiceAsLong(?int $status): void
    {
        $this->failTimes($this->pause(), 3, 503);
        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()));

        if ($status === null) {
            $this->pause()->failed(self::dsn(), 'TransportException', atOnce: false);
        } else {
            $this->pause()->answered(self::dsn(), $status, self::header(null));
        }

        self::assertSame(20, $this->left($this->pause()), 'one failure is enough for a probe');
        $this->time += 20;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()), 'the lease of the first probe belongs to the first pause');
        $this->pause()->answered(self::dsn(), 503, self::header('7'));
        self::assertSame(7, $this->left($this->pause()), 'Retry-After of the probe');
        self::assertCount(3, $this->logger->records);
    }

    public function testAProbeThatNeverAnswersLetsAnotherOneGoAfterItsLease(): void
    {
        $this->failTimes($this->pause(), 3);
        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()));
        $this->time += EnvelopePause::PROBE_SECONDS - 1;
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()));
        ++$this->time;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()), 'the first process ended');
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()));
    }

    public function testAnAnswerThatSaysNothingAboutTheServerLetsTheNextEnvelopeProbe(): void
    {
        $this->failTimes($this->pause(), 3);
        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()));
        $this->pause()->answered(self::dsn(), 413, self::header(null));
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()));
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()));

        $this->pause()->answered(self::dsn(), 401, self::header(null));
        $this->cache->deleteItem($this->stateKey());
        $this->pause()->answered(self::dsn(), 404, self::header(null));
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()), 'no state, nothing to release');
    }

    /**
     * Two processes claim the probe at the same moment ({@see EnvelopePause::claimProbe()}). Process A uses `$race`: in
     * the hook of its write of the probe, process B runs a whole claim.
     */
    public function testTwoProcessesRacingForTheProbe(): void
    {
        $race = new class($this->cache) extends ArrayAdapter {
            public ?Closure $beforeSave = null;

            public ?Closure $afterSave = null;

            public function __construct(private readonly ArrayAdapter $shared)
            {
                parent::__construct();
            }

            public function getItem(mixed $key): CacheItem
            {
                return $this->shared->getItem($key);
            }

            public function save(CacheItemInterface $item): bool
            {
                $probe = str_ends_with($item->getKey(), '_probe');
                if ($probe && $this->beforeSave instanceof Closure) {
                    [$step, $this->beforeSave] = [$this->beforeSave, null];
                    $step();
                }

                $saved = $this->shared->save($item);
                if ($probe && $this->afterSave instanceof Closure) {
                    [$step, $this->afterSave] = [$this->afterSave, null];
                    $step();
                }

                return $saved;
            }
        };
        // Process B read the probe item before A wrote it: its first read of the probe misses.
        $stale = new class($this->cache) extends ArrayAdapter {
            private bool $missed = false;

            public function __construct(private readonly ArrayAdapter $shared)
            {
                parent::__construct();
            }

            public function getItem(mixed $key): CacheItem
            {
                if (!$this->missed && str_ends_with((string) $key, '_probe')) {
                    $this->missed = true;

                    return parent::getItem($key);
                }

                return $this->shared->getItem($key);
            }

            public function save(CacheItemInterface $item): bool
            {
                return $this->shared->save($item);
            }
        };
        $this->failTimes($this->pause(), 3);
        $this->time += 10;

        // B reads, A writes, B writes, A reads back: the last writer owns the probe, A drops.
        $second          = null;
        $race->afterSave = function () use (&$second, $stale): void {
            $second = $this->pause($stale)->admit(self::dsn());
        };
        self::assertSame(EnvelopePause::DROP, $this->pause($race)->admit(self::dsn()));
        self::assertSame(EnvelopePause::PROBE, $second);
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()), 'a third process finds the token');

        // A writes while B has not read yet: B finds A's token.
        $this->time += EnvelopePause::PROBE_SECONDS;
        $race->afterSave = function () use (&$second): void {
            $second = $this->pause()->admit(self::dsn());
        };
        self::assertSame(EnvelopePause::PROBE, $this->pause($race)->admit(self::dsn()));
        self::assertSame(EnvelopePause::DROP, $second);

        // The window: B reads, writes and reads back between A's read and A's write. Both probe, once each.
        $this->time += EnvelopePause::PROBE_SECONDS;
        $race->beforeSave = function () use (&$second): void {
            $second = $this->pause()->admit(self::dsn());
        };
        self::assertSame(EnvelopePause::PROBE, $this->pause($race)->admit(self::dsn()));
        self::assertSame(EnvelopePause::PROBE, $second);
        self::assertSame(EnvelopePause::DROP, $this->pause()->admit(self::dsn()), 'the window is closed once a token is stored');
    }

    public function testAProbeLeaseThatCannotBeReadIsNone(): void
    {
        $this->failTimes($this->pause(), 3);
        $this->time += 10;
        $key   = $this->stateKey() . '_probe';
        $until = $this->time + 5;
        foreach ([
            'x',
            ['token' => 1, 'pause' => $this->time, 'until' => $until],
            ['token' => 'a', 'pause' => $this->time - 1, 'until' => $until],
            ['token' => 'a', 'pause' => $this->time, 'until' => 'x'],
            ['token' => 'a', 'pause' => $this->time, 'until' => $this->time + 3600],
        ] as $value) {
            $this->cache->save($this->cache->getItem($key)->set($value));
            self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()), (string) json_encode($value));
        }
    }

    public function testACacheThatKeepsNoProbeLetsEveryEnvelopeGo(): void
    {
        $cache = new class extends ArrayAdapter {
            public function save(CacheItemInterface $item): bool
            {
                return !str_ends_with($item->getKey(), '_probe') && parent::save($item);
            }
        };
        $pause = $this->pause($cache);
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $this->time += 10;

        self::assertSame(EnvelopePause::PROBE, $pause->admit(self::dsn()));
        self::assertSame(EnvelopePause::PROBE, $pause->admit(self::dsn()), 'as without a pause: nothing is stopped for good');
    }

    public function testASingleTransientFailureLosesNothingAndThreePause(): void
    {
        $this->pause()->answered(self::dsn(), 502, self::header(null));
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()), 'one 502 while a server is replaced');
        self::assertTrue($this->pause()->isCounting(self::dsn()));
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        self::assertFalse($this->pause()->isCounting(self::dsn()));
        self::assertSame([], array_column($this->logger->records, 'message'));

        $this->pause()->answered(self::dsn(), 503, self::header('100'));
        $this->pause()->failed(self::dsn(), 'TransportException', atOnce: false);
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()));
        $this->pause()->answered(self::dsn(), 504, self::header('60'));
        self::assertSame(60, $this->left($this->pause()), 'the third pauses, with its Retry-After');
        self::assertSame('HTTP 504', $this->logger->records[0]['context']['reason']);
    }

    public function testAfterALiftEveryEnvelopeIsSentWithoutAProbe(): void
    {
        $this->failTimes($this->pause(), 3);
        $this->time += 10;
        $this->pause()->lift(self::dsn());
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()));
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()));
        self::assertFalse($this->pause()->isCounting(self::dsn()));

        $this->failTimes($this->pause(), 2);
        self::assertSame(EnvelopePause::SEND, $this->pause()->admit(self::dsn()), 'failures count again');
        $this->pause()->lift(self::dsn());
        $this->failTimes($this->pause(), 1);
        self::assertSame(10, $this->left($this->pause()), 'same length as before the lift');
    }

    public function testEachDroppedEnvelopeIsCountedInTheMetrics(): void
    {
        $metrics = new MetricAggregator(now: fn (): float => $this->time);
        $pause   = new EnvelopePause($this->cache, $this->logger, fn (): float => $this->time, $metrics);
        $pause->answered(self::dsn(), 429, self::header(null));
        for ($i = 0; $i < 4; ++$i) {
            self::assertTrue($pause->drops(self::dsn()));
        }

        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $pause->admit(self::dsn()));
        self::assertSame(EnvelopePause::DROP, $pause->admit(self::dsn()));
        $pause->ignoring(static fn (): int => $pause->admit(self::dsn()));

        $points = $metrics->drain()->points;
        self::assertCount(1, $points);
        self::assertSame([MetricPoint::COUNTER, EnvelopePause::DROPPED_METRIC, '{envelope}', [], 5.0], [$points[0]->kind, $points[0]->name, $points[0]->unit, $points[0]->attributes, $points[0]->value]);

        $pause->answered(self::dsn(), 202, self::header(null));
        self::assertSame(5, $this->logger->records[1]['context']['dropped'], 'the log record says the same');
        self::assertTrue($metrics->drain()->isEmpty(), 'sent Envelopes are not counted');
    }

    public function testAGrowthThatIsNoLengthIsBounded(): void
    {
        $this->pause()->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $key = array_keys($this->cache->getValues())[0];
        $this->cache->save($this->cache->getItem($key)->set(['until' => $this->time - 1, 'growth' => 99999]));
        $this->pause()->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(300, $this->left($this->pause()));

        $this->cache->save($this->cache->getItem($key)->set(['until' => $this->time - 1, 'growth' => -5]));
        $this->pause()->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(10, $this->left($this->pause()));
    }

    public function testAnySuccessClearsTheCount(): void
    {
        for ($i = 0; $i < 20; ++$i) {
            $this->failTimes($this->pause(), 2);
            $this->pause()->answered(self::dsn(), 202, self::header(null));
        }

        self::assertFalse($this->pause()->drops(self::dsn()));
        self::assertSame([], $this->logger->records);
    }

    public function testOldFailuresDoNotCount(): void
    {
        for ($i = 0; $i < 5; ++$i) {
            $this->failTimes($this->pause(), 1);
            $this->time += 200;
        }

        self::assertFalse($this->pause()->drops(self::dsn()));
    }

    /**
     * Process A read the failures, then process B stored a 2xx, then A stores its longer list.
     */
    public function testAFailureStoredTogetherWithASuccessDoesNotBringTheClearedOnesBack(): void
    {
        $race = new class($this->cache) extends ArrayAdapter {
            public ?Closure $afterRead = null;

            public function __construct(private readonly ArrayAdapter $shared)
            {
                parent::__construct();
            }

            public function getItem(mixed $key): CacheItem
            {
                $item = $this->shared->getItem($key);
                if (str_ends_with((string) $key, '_cleared') && $this->afterRead instanceof Closure) {
                    [$step, $this->afterRead] = [$this->afterRead, null];
                    $step();
                }

                return $item;
            }

            public function save(CacheItemInterface $item): bool
            {
                return $this->shared->save($item);
            }
        };
        $this->failTimes($this->pause(), 1);
        $race->afterRead = fn () => $this->pause()->answered(self::dsn(), 202, self::header(null));
        $this->failTimes($this->pause($race), 1);
        $this->failTimes($this->pause(), 1);

        self::assertFalse($this->pause()->drops(self::dsn()), 'two failures since the 2xx, not three');

        // The next 2xx replaces the ids of the first one: the failure that the first one cleared must stay cleared.
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        $this->failTimes($this->pause(), 2);
        self::assertFalse($this->pause()->drops(self::dsn()), 'two failures since the second 2xx');
        $this->failTimes($this->pause(), 1);
        self::assertTrue($this->pause()->drops(self::dsn()));
    }

    public function testASuccessDuringAPauseEndsItOnlyWhenTheServerWasInDoubt(): void
    {
        $this->failTimes($this->pause(), 3);
        self::assertTrue($this->pause()->drops(self::dsn()));
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        self::assertFalse($this->pause()->drops(self::dsn()));

        $this->failTimes($this->pause(), 1, 429);
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        self::assertTrue($this->pause()->drops(self::dsn()));
    }

    public function testAnExplicitSendIgnoresThePauseAndItsSuccessEndsIt(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $pause->ignoring(static function () use ($pause): void {
            self::assertTrue($pause->isIgnored());
            self::assertFalse($pause->drops(self::dsn()));
        });
        self::assertTrue($pause->drops(self::dsn()));

        $pause->ignoring(static fn () => $pause->answered(self::dsn(), 202, self::header(null)));
        self::assertFalse($pause->drops(self::dsn()));
        self::assertFalse($pause->isIgnored());
    }

    public function testRepeatedOrdersAgainstADeadServerDoNotLengthenThePause(): void
    {
        $pause = $this->pause();
        for ($i = 0; $i < 6; ++$i) {
            $pause->lift(self::dsn());
            $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
            self::assertSame(10, $this->left($pause));
        }

        $this->time += 10;
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(20, $this->left($pause), 'without an order it grows');
        $pause->lift(self::dsn());
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(20, $this->left($pause));
    }

    public function testFailuresAreCountedForAllProcessesUntilA2xxOrAPause(): void
    {
        self::assertFalse($this->pause()->isCounting(self::dsn()));
        $this->failTimes($this->pause(), 1);
        self::assertTrue($this->pause()->isCounting(self::dsn()));
        $pause = $this->pause();
        self::assertFalse($pause->ignoring(static fn (): bool => $pause->isCounting(self::dsn())), 'an explicit order keeps its retries');
        self::assertFalse($this->pause(self::brokenCache())->isCounting(self::dsn()));

        $this->pause()->answered(self::dsn(), 202, self::header(null));
        self::assertFalse($this->pause()->isCounting(self::dsn()));
        $this->failTimes($this->pause(), 3);
        self::assertFalse($this->pause()->isCounting(self::dsn()));
    }

    /**
     * The numbers of docs/CONFIGURATION.md: calls of the pause for one Envelope, the send included.
     */
    public function testCacheCallsPerEnvelope(): void
    {
        $cache = new class extends ArrayAdapter {
            public int $reads = 0;

            public int $writes = 0;

            public function getItem(mixed $key): CacheItem
            {
                ++$this->reads;

                return parent::getItem($key);
            }

            public function save(CacheItemInterface $item): bool
            {
                ++$this->writes;

                return parent::save($item);
            }

            /**
             * @return array{int, int}
             */
            public function calls(): array
            {
                $calls       = [$this->reads, $this->writes];
                $this->reads = $this->writes = 0;

                return $calls;
            }
        };
        $pause    = $this->pause($cache);
        $envelope = static function (int $status) use ($pause, $cache): array {
            if (!$pause->drops(self::dsn())) {
                $pause->isCounting(self::dsn());
                $pause->answered(self::dsn(), $status, self::header(null));
            }

            return $cache->calls();
        };

        self::assertSame([4, 0], $envelope(202), 'normal');
        self::assertSame([4, 1], $envelope(500), 'first failure');
        self::assertSame([6, 1], $envelope(500), 'second failure');
        self::assertSame([7, 1], $envelope(202), '2xx that clears them');
        self::assertSame([6, 0], $envelope(202), 'the cleared list still exists');
        $envelope(500);
        $envelope(500);
        self::assertSame([8, 2], $envelope(500), 'third failure');
        self::assertSame([2, 1], $envelope(202), 'dropped');

        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $pause->admit(self::dsn()));
        self::assertSame([3, 1], $cache->calls(), 'the probe: claimed');
        self::assertSame([3, 1], $envelope(202), 'dropped while the probe runs');
        // As EnvelopeTransport does: the probe is sent without retries, so isCounting() is not asked.
        $pause->answered(self::dsn(), 202, self::header(null));
        self::assertSame([4, 0], $cache->calls(), 'the probe: accepted (and one deleteItems())');
        self::assertSame([6, 0], $envelope(202), 'normal again, the cleared list still exists');
    }

    public function testASlowLogHandlerDoesNotLookLikeASlowCache(): void
    {
        $logger = new class(function (): void {
            ++$this->time;
        }) extends AbstractLogger {

            public function __construct(private readonly Closure $work)
            {
            }

            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->work)();
            }
        };
        $pause = new EnvelopePause($this->cache, $logger, fn (): float => $this->time);
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);

        self::assertTrue($pause->drops(self::dsn()), 'the process that opened the pause respects it');
    }

    public function testLiftEndsThePauseAndKeepsTheCount(): void
    {
        $pause = $this->pause();
        $pause->lift(self::dsn());
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertTrue($pause->drops(self::dsn()));
        ++$this->time;
        $pause->lift(self::dsn());
        self::assertFalse($pause->drops(self::dsn()));

        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(1, $this->logger->records[1]['context']['dropped_in_previous_pause']);
        self::assertSame(10, $this->left($pause));
    }

    public function testAServerWhoseClockIsBehindSeesTheLongestPause(): void
    {
        $this->pause()->answered(self::dsn(), 429, self::header('300'));
        $this->time -= 0.02;
        self::assertTrue($this->pause()->drops(self::dsn()));
        $this->time -= 50;
        self::assertTrue($this->pause()->drops(self::dsn()));
    }

    public function testCacheKeysHaveTheLengthThatEveryPoolAccepts(): void
    {
        $this->failTimes($this->pause(), 1);
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        $this->pause()->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $this->pause()->drops(self::dsn());
        $this->time += 10;
        self::assertSame(EnvelopePause::PROBE, $this->pause()->admit(self::dsn()));

        $keys = array_keys($this->cache->getValues());
        self::assertCount(5, $keys);
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_.]{1,64}$/', (string) $key);
        }
    }

    public function testASlowOrFailingCacheIsLeftAloneForAWhile(): void
    {
        foreach ([1.0, null] as $seconds) {
            $calls = 0;
            $pause = $this->pause(function () use (&$calls, $seconds): ArrayAdapter {
                ++$calls;
                $this->time += $seconds ?? 0.0;

                return $seconds === null ? throw new RuntimeException('cache down') : $this->cache;
            });
            for ($i = 0; $i < 10; ++$i) {
                self::assertFalse($pause->drops(self::dsn()));
                $pause->answered(self::dsn(), 202, self::header(null));
            }

            self::assertSame(1, $calls);
            $this->time += 31;
            $pause->drops(self::dsn());
            self::assertSame(2, $calls); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
        }
    }

    public function testAPauseThatCannotBeStoredOverAnOldOneIsNotAnnounced(): void
    {
        $cache = new class extends ArrayAdapter {
            public bool $full = false;

            public function save(CacheItemInterface $item): bool
            {
                return !$this->full && parent::save($item);
            }
        };
        $pause = $this->pause($cache);
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $this->time += 30;
        $cache->full = true;
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);

        self::assertCount(1, $this->logger->records);
    }

    public function testAFatalErrorDuringACallDoesNotLeaveTheFlagsSet(): void
    {
        $pause = $this->pause();
        foreach (['busy', 'ignored'] as $flag) {
            (new ReflectionProperty(EnvelopePause::class, $flag))->setValue($pause, true);
        }

        $pause->forgetInterruptedCall();
        self::assertFalse($pause->isBusy());
        self::assertFalse($pause->isIgnored());
    }

    public function testARefusedEnvelopeKeepsTheGrowth(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $this->time += 30;
        $pause->answered(self::dsn(), 401, self::header(null));
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);

        self::assertSame(20, $this->left($pause));
    }

    public function testRetryAfterSetsTheLengthWithinTheBoundAndDoesNotCountForTheGrowth(): void
    {
        $cases = [
            '45'                                                => 45,
            '1'                                                 => 1,
            '99999999999999999999'                              => 300,
            gmdate('D, d M Y H:i:s \G\M\T', 1_800_000_000 + 90) => 90,
            // Unreadable, zero or in the past: the usual first length.
            '0'                                            => 10,
            '-5'                                           => 10,
            'soon'                                         => 10,
            gmdate('D, d M Y H:i:s \G\M\T', 1_700_000_000) => 10,
        ];
        foreach ($cases as $value => $expected) {
            $this->cache->clear();
            $pause = $this->pause();
            $pause->answered(self::dsn(), 429, self::header((string) $value));
            self::assertSame($expected, $this->left($pause), (string) $value);
        }

        $this->cache->clear();
        $pause = $this->pause();
        $pause->answered(self::dsn(), 429, self::header('200'));
        $this->time += 200;
        $pause->answered(self::dsn(), 429, self::header(null));
        self::assertSame(10, $this->left($pause));
    }

    public function testFailuresAndAnswersOfRequestsStartedBeforeThePauseChangeNothing(): void
    {
        $first  = $this->pause();
        $second = $this->pause();
        $first->failed(self::dsn(), 'HTTP 503', atOnce: true);
        ++$this->time;
        $second->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $second->answered(self::dsn(), 429, self::header('250'));
        $second->answered(self::dsn(), 202, self::header(null));

        self::assertSame(9, $this->left($first));
        self::assertCount(1, $this->logger->records);
    }

    public function testDestinationsNeverShareAPause(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);

        self::assertTrue($pause->drops(self::dsn('https://other:other-secret@beacon.example.test/5')), 'the keys do not matter');
        foreach ([
            'https://pubkey:fixture-secret@beacon.example.test/6',
            'https://pubkey:fixture-secret@other.example.test/5',
            'https://pubkey:fixture-secret@beacon.example.test:9444/5',
        ] as $other) {
            self::assertFalse($pause->drops(self::dsn($other)), $other);
        }
    }

    public function testTheLogSaysOncePerPauseThatItBeganAndHowManyEnvelopesWereDropped(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        for ($i = 0; $i < 5; ++$i) {
            self::assertTrue($this->pause()->drops(self::dsn()), 'any process counts');
        }

        $this->time += 30;
        $pause->failed(self::dsn(), 'HTTP 502', atOnce: true);
        self::assertTrue($pause->drops(self::dsn()));
        self::assertTrue($pause->drops(self::dsn()));
        $this->time += 60;
        $pause->answered(self::dsn(), 202, self::header(null));
        $pause->answered(self::dsn(), 202, self::header(null));

        $flag = ['project_id' => '5', 'nowo_beacon_transport' => true];
        self::assertEquals([
            ['reason' => 'HTTP 503', 'seconds' => 10, 'dropped_in_previous_pause' => 0] + $flag,
            ['reason' => 'HTTP 502', 'seconds' => 20, 'dropped_in_previous_pause' => 5] + $flag,
            ['dropped' => 2] + $flag,
        ], array_column($this->logger->records, 'context'));
        self::assertSame(['error', 'error', 'error'], array_column($this->logger->records, 'level'));
        self::assertSame([], array_filter($this->cache->getValues()), 'nothing is left after the recovery');

        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $this->time += 30;
        $pause->answered(self::dsn(), 202, self::header(null));
        self::assertSame('warning', $this->logger->records[4]['level'], 'nothing was dropped');
    }

    public function testNoCredentialReachesTheCacheOrTheLog(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $pause->drops(self::dsn());

        $dump = json_encode($this->logger->records) . serialize($this->cache->getValues());
        self::assertGreaterThan(1, count(array_keys($this->cache->getValues())));
        foreach (['pubkey', 'fixture-secret', 'beacon.example.test'] as $needle) {
            self::assertStringNotContainsString($needle, $dump);
        }
    }

    public function testACacheThatFailsOrKeepsNothingMeansNoPause(): void
    {
        $caches = [
            'throws'       => self::brokenCache(),
            'null adapter' => new NullAdapter(),
            'no cache'     => static fn (): ?CacheItemPoolInterface => null,
            'no service'   => static fn (): never => throw new RuntimeException('cannot be built'),
        ];
        foreach ($caches as $name => $cache) {
            $pause = $this->pause($cache);
            $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
            self::assertFalse($pause->drops(self::dsn()), $name);
            $pause->answered(self::dsn(), 202, self::header(null));
            self::assertFalse($pause->isBusy(), $name);
        }

        self::assertSame([], $this->logger->records, 'no pause is announced');
    }

    public function testACacheThatStopsStoringNeverStopsEnvelopesForGood(): void
    {
        $cache = new class extends ArrayAdapter {
            public bool $full = false;

            public function save(CacheItemInterface $item): bool
            {
                return $this->full ? throw new RuntimeException('disk full') : parent::save($item);
            }

            public function deleteItems(array $keys): bool
            {
                return !$this->full && parent::deleteItems($keys);
            }
        };
        $pause = $this->pause($cache);
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $cache->full = true;

        self::assertTrue($pause->drops(self::dsn()), 'dropped although it cannot be counted');
        $this->time += 30;
        self::assertFalse($pause->drops(self::dsn()));
        $pause->answered(self::dsn(), 202, self::header(null));
        self::assertFalse($pause->drops(self::dsn()));
        self::assertCount(1, $this->logger->records, 'a recovery that cannot be stored is not announced at every send');
    }

    public function testAForeignValueOrAClockThatWentBackNeverStopsEnvelopes(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        $key = array_keys($this->cache->getValues())[0];

        foreach (['x', [], ['until' => 'x', 'growth' => 30], ['until' => $this->time + 5, 'growth' => null], ['until' => $this->time + 86400, 'growth' => 30]] as $value) {
            $this->cache->save($this->cache->getItem($key)->set($value));
            self::assertFalse($pause->drops(self::dsn()));
        }

        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertTrue($pause->drops(self::dsn()));
        $this->time -= 7200;
        self::assertFalse($pause->drops(self::dsn()));
    }

    public function testEnvelopesCausedByTheCacheCallItselfAreDropped(): void
    {
        $pause  = null;
        $nested = [];
        $cache  = static function () use (&$pause, &$nested): never {
            self::assertInstanceOf(EnvelopePause::class, $pause); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
            $nested[] = [$pause->isBusy(), $pause->drops(self::dsn())];
            $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
            throw new RuntimeException('cache down');
        };
        $pause = $this->pause($cache);

        self::assertFalse($pause->drops(self::dsn()));
        self::assertSame([[true, true]], $nested, 'one cache call, no recursion');
        self::assertFalse($pause->isBusy());
    }

    public function testALoggerThatThrowsNeverReachesTheCaller(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('log down');
            }
        };
        $pause = new EnvelopePause($this->cache, $logger, fn (): float => $this->time);
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);

        self::assertTrue($pause->drops(self::dsn()));
    }

    public function testTheRealClockIsTheDefault(): void
    {
        $pause = new EnvelopePause($this->cache);
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);

        self::assertTrue($pause->drops(self::dsn()));
    }

    /**
     * Cache key of the state of the default destination.
     */
    private function stateKey(): string
    {
        $keys = array_values(array_filter(array_map(strval(...), array_keys($this->cache->getValues())), static fn (string $key): bool => preg_match('/_[0-9a-f]{24}$/', $key) === 1));
        self::assertCount(1, $keys);

        return $keys[0];
    }

    private static function brokenCache(): CacheItemPoolInterface
    {
        return new class extends ArrayAdapter {
            public function getItem(mixed $key): CacheItem
            {
                throw new RuntimeException('cache down');
            }
        };
    }
}
