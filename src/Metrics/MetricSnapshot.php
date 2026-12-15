<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

/**
 * Everything one export window holds: the series, the number of observations dropped, and the window (Unix
 * nanoseconds).
 *
 * @internal
 */
final class MetricSnapshot
{
    /**
     * @param list<MetricPoint> $points
     */
    public function __construct(
        public readonly array $points,
        public readonly int $dropped,
        public readonly int $startNanos,
        public readonly int $endNanos,
    ) {
    }

    /**
     * Whether there is nothing to export.
     */
    public function isEmpty(): bool
    {
        return $this->points === [] && $this->dropped === 0;
    }
}
