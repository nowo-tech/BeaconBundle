<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Instrumentation;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Nowo\Beacon\Breadcrumb\BreadcrumbBuffer as CoreBreadcrumbBuffer;
use Nowo\Beacon\Span\SpanBuffer as CoreSpanBuffer;
use Nowo\BeaconBundle\Breadcrumb\BreadcrumbBuffer;
use SensitiveParameter;

/**
 * Opt-in Doctrine DBAL middleware that records SQL spans and breadcrumbs.
 *
 * Only registered when `instrumentation.doctrine` is true and doctrine/dbal is installed.
 */
final class DoctrineSqlMiddleware implements Middleware
{
    public function __construct(
        private readonly CoreSpanBuffer|SpanBuffer $spanBuffer,
        private readonly CoreBreadcrumbBuffer|BreadcrumbBuffer $breadcrumbBuffer,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function wrap(Driver $driver): Driver
    {
        return new BeaconTracingDriver($driver, $this->spanBuffer, $this->breadcrumbBuffer);
    }
}

/**
 * @internal
 */
final class BeaconTracingDriver extends AbstractDriverMiddleware
{
    public function __construct(
        Driver $driver,
        private readonly CoreSpanBuffer|SpanBuffer $spanBuffer,
        private readonly CoreBreadcrumbBuffer|BreadcrumbBuffer $breadcrumbBuffer,
    ) {
        parent::__construct($driver);
    }

    public function connect(
        #[SensitiveParameter]
        array $params,
    ): DriverConnection {
        $connection = parent::connect($params);

        $class = DbalCompat::execReturnsOnlyInt() ? Dbal3BeaconTracingConnection::class : Dbal4BeaconTracingConnection::class;

        return new $class($connection, $this->spanBuffer, $this->breadcrumbBuffer);
    }
}
