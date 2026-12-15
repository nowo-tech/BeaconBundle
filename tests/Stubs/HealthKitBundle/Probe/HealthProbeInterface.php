<?php

declare(strict_types=1);

namespace Nowo\HealthKitBundle\Probe;

/**
 * Dev stub of nowo-tech/health-kit-bundle's probe contract (same signature as 1.x).
 */
interface HealthProbeInterface
{
    public function check(float $timeout): ProbeResult;
}
