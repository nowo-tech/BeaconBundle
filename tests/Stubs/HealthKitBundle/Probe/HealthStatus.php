<?php

declare(strict_types=1);

namespace Nowo\HealthKitBundle\Probe;

/**
 * Dev stub of nowo-tech/health-kit-bundle's probe status (same cases as 1.x).
 */
enum HealthStatus: string
{
    case Ok       = 'ok';
    case Degraded = 'degraded';
    case Error    = 'error';
}
