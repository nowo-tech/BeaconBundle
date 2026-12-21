<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function count;
use function date_default_timezone_get;
use function date_default_timezone_set;
use function hash;
use function memory_get_usage;
use function print_r;
use function str_contains;
use function str_repeat;

#[CoversClass(UsageAggregator::class)]
#[CoversClass(UsageWindow::class)]
final class UsageAggregatorTest extends TestCase
{
    /** 2026-12-21T10:00:00Z */
    private const HOUR = 1797847200;

    private float $time = self::HOUR + 120.5;

    private function aggregator(int $maxRoutes = UsageAggregator::MAX_ROUTES, int $maxTokens = UsageAggregator::MAX_TOKENS): UsageAggregator
    {
        return new UsageAggregator($maxRoutes, $maxTokens, fn (): float => $this->time);
    }

    private static function token(string $seed): string
    {
        return hash('sha256', $seed, true);
    }

    public function testCountsPerHourRouteAndOutcome(): void
    {
        $aggregator = $this->aggregator();
        self::assertTrue($aggregator->isEmpty());
        $aggregator->record('invoice_show', 200, self::token('a'));
        $aggregator->record('invoice_show', 302, self::token('a'));
        $aggregator->record('invoice_show', 101, self::token('b'));
        $aggregator->record('invoice_show', 404, self::token('c'));
        $aggregator->record('invoice_show', 503, self::token('d'));
        self::assertFalse($aggregator->isEmpty());

        $window = $aggregator->drain();
        self::assertSame([self::HOUR => ['invoice_show' => [3, 1, 1, [self::token('a'), self::token('b')]]]], $window->hours, 'people only for 1xx-3xx, each once');
        self::assertSame(0, $window->droppedRequests);
        self::assertSame(0, $window->droppedTokens);
        self::assertFalse($window->isEmpty());
        self::assertTrue($aggregator->isEmpty(), 'drain empties it');
        self::assertTrue($aggregator->drain()->isEmpty());
    }

    public function testHoursAreWholeUtcHoursWhateverThePhpTimeZone(): void
    {
        $zone = date_default_timezone_get();
        // @phpstan-ignore frankenphp.worker.noDateDefaultTimezoneSet (test only, restored in finally)
        date_default_timezone_set('Pacific/Chatham');

        try {
            $aggregator = $this->aggregator();
            $this->time = self::HOUR - 0.5;
            $aggregator->record('home', 200);
            $this->time = self::HOUR;
            $aggregator->record('home', 200);
            $this->time = self::HOUR + 3599.9;
            $aggregator->record('home', 200);

            self::assertSame([self::HOUR - 3600 => ['home' => [1, 0, 0, []]], self::HOUR => ['home' => [2, 0, 0, []]]], $aggregator->drain()->hours);
        } finally {
            // @phpstan-ignore frankenphp.worker.noDateDefaultTimezoneSet (test only: restores the zone)
            date_default_timezone_set($zone);
        }
    }

    public function testHoursAreDrainedInAscendingOrder(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->record('home', 200);
        $this->time -= 7200;
        $aggregator->record('home', 200);

        self::assertSame([self::HOUR - 7200, self::HOUR], array_keys($aggregator->drain()->hours));
    }

    public function testRouteNamesBeaconWouldRefuseAreGrouped(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->record('', 404);
        $aggregator->record('café_show', 200);
        $aggregator->record(str_repeat('r', 192), 200);
        $aggregator->record(' padded', 200);
        $aggregator->record(str_repeat('r', 191), 200);
        $aggregator->record('404', 200);

        $routes = $aggregator->drain()->hours[self::HOUR];
        self::assertSame([0, 1, 0, []], $routes[UsageAggregator::UNMATCHED]);
        self::assertSame([3, 0, 0, []], $routes[UsageAggregator::INVALID_ROUTE]);
        self::assertSame([1, 0, 0, []], $routes[str_repeat('r', 191)]);
        self::assertArrayHasKey('404', $routes);
    }

    public function testOnlyRawTokensOfOkAnswersAreKept(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->record('home', 200, 'alice@example.test');
        $aggregator->record('home', 200, '');
        $aggregator->record('home', 500, self::token('a'));

        self::assertSame([2, 0, 1, []], $aggregator->drain()->hours[self::HOUR]['home']);
    }

    public function testRoutesOverTheBoundAreDroppedAndReported(): void
    {
        $aggregator = $this->aggregator(2);
        $aggregator->record('a', 200, self::token('1'));
        $aggregator->record('b', 200);
        $aggregator->record('c', 200, self::token('2'));
        $aggregator->record('c', 404);
        $aggregator->record('a', 200, self::token('3'));

        $window = $aggregator->drain();
        self::assertSame(['a', 'b'], array_keys($window->hours[self::HOUR]));
        self::assertSame(2, $window->droppedRequests);
        self::assertSame(1, $window->droppedTokens);
        self::assertSame([2, 0, 0, [self::token('1'), self::token('3')]], $window->hours[self::HOUR]['a']);
    }

    public function testAtMostFiveHundredRoutesPerHourAndTwoThousandInAll(): void
    {
        $aggregator = new UsageAggregator(50000, 50000, fn (): float => $this->time);
        for ($hour = 0; $hour < 5; ++$hour) {
            $this->time = self::HOUR + $hour * 3600;
            for ($route = 0; $route < 501; ++$route) {
                $aggregator->record('route_' . $route, 200);
            }
        }

        $window = $aggregator->drain();
        $count  = 0;
        foreach ($window->hours as $routes) {
            self::assertLessThanOrEqual(UsageAggregator::MAX_ROUTES_PER_HOUR, count($routes));
            $count += count($routes);
        }

        self::assertSame(UsageAggregator::MAX_ROUTES, $count);
        self::assertSame(5 * 501 - UsageAggregator::MAX_ROUTES, $window->droppedRequests);
    }

    public function testTokensOverTheBoundAreDroppedAndReported(): void
    {
        $aggregator = $this->aggregator(10, 1);
        $aggregator->record('a', 200, self::token('1'));
        $aggregator->record('a', 200, self::token('1'));
        $aggregator->record('a', 200, self::token('2'));
        $aggregator->record('b', 200, self::token('1'));

        $window = $aggregator->drain();
        self::assertSame([3, 0, 0, [self::token('1')]], $window->hours[self::HOUR]['a'], 'requests still counted');
        self::assertSame([1, 0, 0, []], $window->hours[self::HOUR]['b']);
        self::assertSame(0, $window->droppedRequests);
        self::assertSame(2, $window->droppedTokens);

        $none = $this->aggregator(10, 0);
        $none->record('a', 200, self::token('1'));
        self::assertSame(1, $none->drain()->droppedTokens);
    }

    public function testMemoryStaysBoundedUnderAnyTraffic(): void
    {
        $aggregator = $this->aggregator();
        for ($i = 0; $i < 2000; ++$i) {
            $this->time = self::HOUR + intdiv($i, 500) * 3600;
            $aggregator->record('route_' . $i, 200, self::token('person-' . $i));
        }

        for ($i = 2000; $i < 20000; ++$i) {
            $aggregator->record('route_1999', 200, self::token('person-' . $i));
        }

        $before = memory_get_usage();
        for ($i = 0; $i < 50000; ++$i) {
            $aggregator->record('new_route_' . $i, 200, self::token('extra-' . $i));
            $aggregator->record('route_1999', 200, self::token('extra-' . $i));
        }

        self::assertLessThan(64 * 1024, memory_get_usage() - $before, 'a full aggregate does not grow');
        $window = $aggregator->drain();
        self::assertSame(50000, $window->droppedRequests);
        self::assertSame(100000, $window->droppedTokens);
    }

    public function testDumpsShowCountsOnly(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->record('home', 200, self::token('a'));

        self::assertSame(['entries' => 1, 'tokens' => 1, 'dropped_requests' => 0, 'dropped_tokens' => 0], $aggregator->__debugInfo());
        self::assertFalse(str_contains(print_r($aggregator, true), self::token('a')));
    }

    public function testBoundsAboveTheContractAreClamped(): void
    {
        $aggregator = new UsageAggregator(99999, 99999, fn (): float => $this->time);
        for ($i = 0; $i < UsageAggregator::MAX_TOKENS + 1; ++$i) {
            $aggregator->record('home', 200, self::token('p' . $i));
        }

        self::assertSame(1, $aggregator->drain()->droppedTokens);
    }

    public function testMergeAddsSpooledCountsWithTheSameBounds(): void
    {
        $aggregator = new UsageAggregator(2, 2, static fn (): float => self::HOUR);
        $a          = hash('sha256', 'a', true);
        $b          = hash('sha256', 'b', true);
        $c          = hash('sha256', 'c', true);

        $aggregator->merge(self::HOUR, 'home', 3, 1, 0, [$a, $a, 'short']);
        $aggregator->merge(self::HOUR, 'home', 2, 0, 1, [$b, $c]);
        $aggregator->merge(self::HOUR, "bad\x01name", 1, 0, 0, []);
        $aggregator->merge(self::HOUR, 'third', 4, 2, 1, [$c]);
        $aggregator->addDropped(5, 6);

        $window = $aggregator->drain();
        self::assertSame([5, 1, 1, [$a, $b]], $window->hours[self::HOUR]['home'], 'duplicates and invalid tokens skipped; the token bound applies');
        self::assertSame([1, 0, 0, []], $window->hours[self::HOUR][UsageAggregator::INVALID_ROUTE]);
        self::assertSame(5 + 7, $window->droppedRequests, 'the route bound applies');
        self::assertSame(6 + 1 + 1, $window->droppedTokens);
    }

    public function testMergeKeepsThePerHourRouteBound(): void
    {
        $aggregator = new UsageAggregator();
        for ($i = 0; $i <= UsageAggregator::MAX_ROUTES_PER_HOUR; ++$i) {
            $aggregator->merge(self::HOUR, 'r' . $i, 1, 0, 0, []);
        }

        $window = $aggregator->drain();
        self::assertCount(UsageAggregator::MAX_ROUTES_PER_HOUR, $window->hours[self::HOUR]);
        self::assertSame(1, $window->droppedRequests);
    }
}
