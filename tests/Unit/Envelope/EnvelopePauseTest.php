<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Envelope;

use Closure;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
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
use function count;
use function gmdate;
use function json_encode;
use function serialize;
use function str_ends_with;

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

        return $seconds;
    }

    public function testThePauseGrowsUpToTheCapAndStartsAgainAfterAnAcceptedEnvelope(): void
    {
        $pause = $this->pause();
        self::assertFalse($pause->drops(self::dsn()));

        $lengths = [];
        for ($i = 0; $i < 6; ++$i) {
            $pause->failed(self::dsn(), 'HTTP 503');
            $lengths[] = $left = $this->left($pause);
            $this->time += $left;
        }

        self::assertSame([30, 60, 120, 240, 300, 300], $lengths);

        $pause->answered(self::dsn(), 202, self::header(null));
        $pause->failed(self::dsn(), 'HTTP 503');
        self::assertSame(30, $this->left($pause));
    }

    /**
     * @return iterable<string, array{int, bool}>
     */
    public static function statuses(): iterable
    {
        foreach ([408, 429, 502, 503, 504] as $status) {
            yield (string) $status => [$status, true];
        }

        foreach ([500, 501, 507, 599, 200, 202, 302, 400, 401, 403, 404, 405, 413, 422] as $status) {
            yield (string) $status => [$status, false];
        }
    }

    #[DataProvider('statuses')]
    public function testOneAnswerPausesOnlyWhenTheServerCannotTakeAnyRequest(int $status, bool $pauses): void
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
        self::assertSame(30, $this->left($this->pause()));

        $this->time += 30;
        $this->failTimes($this->pause(), 2);
        self::assertFalse($this->pause()->drops(self::dsn()), 'after a pause the count starts again');
        $this->failTimes($this->pause(), 1);
        self::assertSame(60, $this->left($this->pause()));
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

        $this->failTimes($this->pause(), 1, 503);
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        self::assertTrue($this->pause()->drops(self::dsn()));
    }

    public function testAnExplicitSendIgnoresThePauseAndItsSuccessEndsIt(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503');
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
            $pause->failed(self::dsn(), 'HTTP 503');
            self::assertSame(30, $this->left($pause));
        }

        $this->time += 30;
        $pause->failed(self::dsn(), 'HTTP 503');
        self::assertSame(60, $this->left($pause), 'without an order it grows');
        $pause->lift(self::dsn());
        $pause->failed(self::dsn(), 'HTTP 503');
        self::assertSame(60, $this->left($pause));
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
        $pause->failed(self::dsn(), 'HTTP 503');

        self::assertTrue($pause->drops(self::dsn()), 'the process that opened the pause respects it');
    }

    public function testLiftEndsThePauseAndKeepsTheCount(): void
    {
        $pause = $this->pause();
        $pause->lift(self::dsn());
        $pause->failed(self::dsn(), 'HTTP 503');
        self::assertTrue($pause->drops(self::dsn()));
        ++$this->time;
        $pause->lift(self::dsn());
        self::assertFalse($pause->drops(self::dsn()));

        $pause->failed(self::dsn(), 'HTTP 503');
        self::assertSame(1, $this->logger->records[1]['context']['dropped_in_previous_pause']);
        self::assertSame(30, $this->left($pause));
    }

    public function testAServerWhoseClockIsBehindSeesTheLongestPause(): void
    {
        $this->pause()->answered(self::dsn(), 503, self::header('300'));
        $this->time -= 0.02;
        self::assertTrue($this->pause()->drops(self::dsn()));
        $this->time -= 50;
        self::assertTrue($this->pause()->drops(self::dsn()));
    }

    public function testCacheKeysHaveTheLengthThatEveryPoolAccepts(): void
    {
        $this->failTimes($this->pause(), 1);
        $this->pause()->answered(self::dsn(), 202, self::header(null));
        $this->pause()->failed(self::dsn(), 'HTTP 503');
        $this->pause()->drops(self::dsn());

        $keys = array_keys($this->cache->getValues());
        self::assertCount(4, $keys);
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
        $pause->failed(self::dsn(), 'HTTP 503');
        $this->time += 30;
        $cache->full = true;
        $pause->failed(self::dsn(), 'HTTP 503');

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
        $pause->failed(self::dsn(), 'HTTP 503');
        $this->time += 30;
        $pause->answered(self::dsn(), 401, self::header(null));
        $pause->failed(self::dsn(), 'HTTP 503');

        self::assertSame(60, $this->left($pause));
    }

    public function testRetryAfterSetsTheLengthWithinTheBoundAndDoesNotCountForTheGrowth(): void
    {
        $cases = [
            '45'                                                => 45,
            '1'                                                 => 1,
            '99999999999999999999'                              => 300,
            gmdate('D, d M Y H:i:s \G\M\T', 1_800_000_000 + 90) => 90,
            // Unreadable, zero or in the past: the usual first length.
            '0'                                            => 30,
            '-5'                                           => 30,
            'soon'                                         => 30,
            gmdate('D, d M Y H:i:s \G\M\T', 1_700_000_000) => 30,
        ];
        foreach ($cases as $value => $expected) {
            $this->cache->clear();
            $pause = $this->pause();
            $pause->answered(self::dsn(), 429, self::header((string) $value));
            self::assertSame($expected, $this->left($pause), (string) $value);
        }

        $this->cache->clear();
        $pause = $this->pause();
        $pause->answered(self::dsn(), 503, self::header('200'));
        $this->time += 200;
        $pause->answered(self::dsn(), 503, self::header(null));
        self::assertSame(30, $this->left($pause));
    }

    public function testFailuresAndAnswersOfRequestsStartedBeforeThePauseChangeNothing(): void
    {
        $first  = $this->pause();
        $second = $this->pause();
        $first->failed(self::dsn(), 'HTTP 503');
        ++$this->time;
        $second->failed(self::dsn(), 'HTTP 503');
        $second->answered(self::dsn(), 429, self::header('250'));
        $second->answered(self::dsn(), 202, self::header(null));

        self::assertSame(29, $this->left($first));
        self::assertCount(1, $this->logger->records);
    }

    public function testDestinationsNeverShareAPause(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503');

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
        $pause->failed(self::dsn(), 'HTTP 503');
        for ($i = 0; $i < 5; ++$i) {
            self::assertTrue($this->pause()->drops(self::dsn()), 'any process counts');
        }

        $this->time += 30;
        $pause->failed(self::dsn(), 'HTTP 502');
        self::assertTrue($pause->drops(self::dsn()));
        self::assertTrue($pause->drops(self::dsn()));
        $this->time += 60;
        $pause->answered(self::dsn(), 202, self::header(null));
        $pause->answered(self::dsn(), 202, self::header(null));

        $flag = ['project_id' => '5', 'nowo_beacon_transport' => true];
        self::assertEquals([
            ['reason' => 'HTTP 503', 'seconds' => 30, 'dropped_in_previous_pause' => 0] + $flag,
            ['reason' => 'HTTP 502', 'seconds' => 60, 'dropped_in_previous_pause' => 5] + $flag,
            ['dropped' => 2] + $flag,
        ], array_column($this->logger->records, 'context'));
        self::assertSame(['error', 'error', 'error'], array_column($this->logger->records, 'level'));
        self::assertSame([], array_filter($this->cache->getValues()), 'nothing is left after the recovery');

        $pause->failed(self::dsn(), 'HTTP 503');
        $this->time += 30;
        $pause->answered(self::dsn(), 202, self::header(null));
        self::assertSame('warning', $this->logger->records[4]['level'], 'nothing was dropped');
    }

    public function testNoCredentialReachesTheCacheOrTheLog(): void
    {
        $pause = $this->pause();
        $pause->failed(self::dsn(), 'HTTP 503');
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
            $pause->failed(self::dsn(), 'HTTP 503');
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
        $pause->failed(self::dsn(), 'HTTP 503');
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
        $pause->failed(self::dsn(), 'HTTP 503');
        $key = array_keys($this->cache->getValues())[0];

        foreach (['x', [], ['until' => 'x', 'growth' => 30], ['until' => $this->time + 5, 'growth' => null], ['until' => $this->time + 86400, 'growth' => 30]] as $value) {
            $this->cache->save($this->cache->getItem($key)->set($value));
            self::assertFalse($pause->drops(self::dsn()));
        }

        $pause->failed(self::dsn(), 'HTTP 503');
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
            $pause->failed(self::dsn(), 'HTTP 503');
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
        $pause->failed(self::dsn(), 'HTTP 503');

        self::assertTrue($pause->drops(self::dsn()));
    }

    public function testTheRealClockIsTheDefault(): void
    {
        $pause = new EnvelopePause($this->cache);
        $pause->failed(self::dsn(), 'HTTP 503');

        self::assertTrue($pause->drops(self::dsn()));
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
