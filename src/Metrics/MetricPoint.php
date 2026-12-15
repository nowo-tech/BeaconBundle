<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

/**
 * One aggregated series drained from the {@see MetricAggregator} for a single export window.
 *
 * @internal
 */
final class MetricPoint
{
    public const COUNTER = 'counter';

    public const GAUGE = 'gauge';

    public const HISTOGRAM = 'histogram';

    /**
     * @param self::COUNTER|self::GAUGE|self::HISTOGRAM $kind
     * @param array<string, string> $attributes
     * @param list<float> $bounds explicit bucket bounds (histogram only)
     * @param list<int> $buckets bucket counts, one more than bounds (histogram only)
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $name,
        public readonly string $unit,
        public readonly array $attributes,
        public readonly float $value,
        public readonly int $count = 0,
        public readonly float $min = 0.0,
        public readonly float $max = 0.0,
        public readonly array $bounds = [],
        public readonly array $buckets = [],
    ) {
    }
}
