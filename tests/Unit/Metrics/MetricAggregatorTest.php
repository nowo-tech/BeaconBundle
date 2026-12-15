<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Metrics\MetricPoint;
use Nowo\BeaconBundle\Metrics\MetricSnapshot;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function count;
use function str_repeat;

use const INF;
use const NAN;

#[CoversClass(MetricAggregator::class)]
#[CoversClass(MetricPoint::class)]
#[CoversClass(MetricSnapshot::class)]
final class MetricAggregatorTest extends TestCase
{
    private float $time = 1000.0;

    /**
     * @param list<string> $allowed
     */
    private function aggregator(int $max = 500, array $allowed = []): MetricAggregator
    {
        return new MetricAggregator($max, $allowed, fn (): float => $this->time);
    }

    public function testCounterSumsAndDrainResetsTheWindow(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->counter('jobs.done', 2.0);
        $aggregator->counter('jobs.done', 3.0);
        $this->time = 1010.0;

        $snapshot = $aggregator->drain();

        self::assertCount(1, $snapshot->points);
        self::assertSame(MetricPoint::COUNTER, $snapshot->points[0]->kind);
        self::assertSame(5.0, $snapshot->points[0]->value);
        self::assertSame(1_000_000_000_000, $snapshot->startNanos);
        self::assertSame(1_010_000_000_000, $snapshot->endNanos);
        self::assertFalse($snapshot->isEmpty());
        self::assertSame(0, $aggregator->seriesCount());

        $this->time = 1020.0;
        $next       = $aggregator->drain();
        self::assertTrue($next->isEmpty(), 'delta temporality: the next window starts empty');
        self::assertSame(1_010_000_000_000, $next->startNanos);
    }

    public function testGaugeKeepsTheLastValue(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->gauge('queue.depth', 4.0);
        $aggregator->gauge('queue.depth', 7.5);

        self::assertSame(7.5, $aggregator->drain()->points[0]->value);
    }

    public function testHistogramBucketsCountSumMinMax(): void
    {
        $aggregator = $this->aggregator();
        foreach ([0.001, 0.2, 0.2, 30.0] as $value) {
            $aggregator->histogram('op.duration', $value, [], true, 's');
        }

        $point = $aggregator->drain()->points[0];

        self::assertSame(MetricPoint::HISTOGRAM, $point->kind);
        self::assertSame(4, $point->count);
        self::assertEqualsWithDelta(30.401, $point->value, 0.0001);
        self::assertSame(0.001, $point->min);
        self::assertSame(30.0, $point->max);
        self::assertSame('s', $point->unit);
        self::assertCount(count(MetricAggregator::DURATION_BOUNDS) + 1, $point->buckets);
        self::assertSame(1, $point->buckets[0]);
        self::assertSame(2, $point->buckets[5], '0.2 falls in (0.1, 0.25]');
        self::assertSame(1, $point->buckets[11], 'overflow bucket');
        self::assertSame(MetricAggregator::DURATION_BOUNDS, $point->bounds);
    }

    public function testInvalidObservationsAreDroppedAndCounted(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->counter('ok', -1.0);
        $aggregator->counter('1bad', 1.0);
        $aggregator->counter('has space', 1.0);
        $aggregator->gauge('nan', NAN);
        $aggregator->gauge('inf', INF);

        $snapshot = $aggregator->drain();

        self::assertSame([], $snapshot->points);
        self::assertSame(5, $snapshot->dropped);
        self::assertFalse($snapshot->isEmpty(), 'a window that only dropped is still reported');
        self::assertSame(0, $aggregator->drain()->dropped);
    }

    public function testSeriesCapDropsNewSeriesButKeepsUpdatingExistingOnes(): void
    {
        $aggregator = $this->aggregator(2, ['k']);
        $aggregator->counter('a', 1.0, ['k' => '1']);
        $aggregator->counter('a', 1.0, ['k' => '2']);
        $aggregator->counter('a', 1.0, ['k' => '3']);
        $aggregator->counter('a', 1.0, ['k' => '1']);

        $snapshot = $aggregator->drain();

        self::assertCount(2, $snapshot->points);
        self::assertSame(1, $snapshot->dropped);
        self::assertSame(2.0, $snapshot->points[0]->value);
    }

    public function testBuiltInInstrumentsLeaveAFifthOfTheCapToApplicationMetrics(): void
    {
        $aggregator = $this->aggregator(10, ['k']);
        for ($i = 0; $i < 20; ++$i) {
            $aggregator->counter('http', 1.0, ['route' => 'r' . $i], true);
        }

        self::assertSame(8, $aggregator->seriesCount(), 'built-ins stop at 80% of max_series');

        $aggregator->counter('app', 1.0, ['k' => 'a']);
        $aggregator->counter('app', 1.0, ['k' => 'b']);
        $aggregator->counter('app', 1.0, ['k' => 'c']);

        $snapshot = $aggregator->drain();
        self::assertCount(10, $snapshot->points, 'the application still has its reserve');
        self::assertSame(12 + 1, $snapshot->dropped);
    }

    public function testUntrustedAttributesFollowTheAllowlist(): void
    {
        $aggregator = $this->aggregator(10, ['plan', 'flag', 'ratio', 'blob', 'note']);
        $aggregator->counter('c', 1.0, [
            'plan'  => 'pro',
            'email' => 'a@b.example',
            'flag'  => true,
            'ratio' => 0.5,
            'blob'  => ['nested'],
            'note'  => 'contact me at jane.doe@example.com',
        ]);

        $attributes = $aggregator->drain()->points[0]->attributes;

        self::assertSame(['flag', 'note', 'plan', 'ratio'], array_keys($attributes), 'sorted, allowlisted, scalars only');
        self::assertSame('true', $attributes['flag']);
        self::assertSame('0.5', $attributes['ratio']);
        self::assertStringNotContainsString('jane.doe@example.com', $attributes['note'], 'redacted like any free text');
    }

    public function testTrustedAttributesBypassTheAllowlistButAreBounded(): void
    {
        $aggregator = $this->aggregator();
        $attributes = [];
        for ($i = 0; $i < 12; ++$i) {
            $attributes['k' . $i] = 'v';
        }

        $attributes['long'] = str_repeat('é', 300);
        $aggregator->counter('c', 1.0, ['http.route' => '/u/{id}'], true);
        $aggregator->counter('d', 1.0, $attributes, true);

        $points = $aggregator->drain()->points;

        self::assertSame(['http.route' => '/u/{id}'], $points[0]->attributes);
        self::assertCount(MetricAggregator::MAX_ATTRIBUTES, $points[1]->attributes);
    }

    public function testValuesAreCutAndInvalidUtf8IsDropped(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->counter('c', 1.0, ['a' => str_repeat('é', 300), 'b' => "\xFF\xFE", 'c' => null], true);

        $attributes = $aggregator->drain()->points[0]->attributes;

        self::assertSame(MetricAggregator::MAX_VALUE_LENGTH, mb_strlen($attributes['a']));
        self::assertArrayNotHasKey('b', $attributes);
        self::assertArrayNotHasKey('c', $attributes);
    }

    public function testHistogramBoundsAreFixedByTheFirstObservation(): void
    {
        $aggregator = $this->aggregator();
        $aggregator->histogram('n', 3.0, [], true, '1', MetricAggregator::COUNT_BOUNDS);
        $aggregator->histogram('n', 3.0, [], true, '1');

        $point = $aggregator->drain()->points[0];

        self::assertSame(MetricAggregator::COUNT_BOUNDS, $point->bounds);
        self::assertSame(2, $point->count);
        self::assertSame(2, $point->buckets[3], '3 falls in (2, 5]');
    }
}
