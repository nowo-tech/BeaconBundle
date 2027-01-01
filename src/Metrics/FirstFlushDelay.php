<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Closure;

use function max;
use function min;
use function random_int;

/**
 * Delay before the first export of a persistent process (1.31.0): random within one interval, so the workers that a
 * deploy starts together do not all export at the same second, then or later. It never makes the first export later
 * than one interval. Classic processes export at terminate and do not use it.
 *
 * @internal
 */
final class FirstFlushDelay
{
    /** @var Closure(int, int): int */
    private readonly Closure $random;

    /**
     * @param (Closure(int, int): int)|null $random integer between two bounds (both included); injectable for tests
     */
    public function __construct(?Closure $random = null)
    {
        $this->random = $random ?? static fn (int $min, int $max): int => random_int($min, $max);
    }

    /**
     * Seconds, from 1 to `$interval`.
     */
    public function seconds(int $interval): int
    {
        $interval = max(1, $interval);

        return max(1, min($interval, ($this->random)(1, $interval)));
    }
}
