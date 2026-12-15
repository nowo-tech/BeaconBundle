<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Nowo\BeaconBundle\Metrics\BeaconMetrics;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(BeaconMetrics::class)]
final class BeaconMetricsTest extends TestCase
{
    public function testDisabledFacadeIsANoOp(): void
    {
        $metrics = new BeaconMetrics();

        $metrics->counter('a');
        $metrics->gauge('b', 1);
        $metrics->histogram('c', 1);

        self::assertFalse($metrics->isEnabled());
    }

    public function testEnabledFacadeRecordsThroughTheAllowlist(): void
    {
        $aggregator = new MetricAggregator(10, ['plan']);
        $metrics    = new BeaconMetrics($aggregator);

        $metrics->counter('orders.created', 2, ['plan' => 'pro', 'user_id' => 42]);
        $metrics->gauge('orders.open', 3.5);
        $metrics->histogram('orders.value', 12);

        self::assertTrue($metrics->isEnabled());
        $points = $aggregator->drain()->points;
        self::assertCount(3, $points);
        self::assertSame(['plan' => 'pro'], $points[0]->attributes);
        self::assertSame(2.0, $points[0]->value);
    }
}
