<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Nowo\BeaconBundle\Instrumentation\DbalCompat;
use SensitiveParameter;

/**
 * DBAL middleware that counts the statements run through `query()` / `exec()` and the prepared ones (a prepared statement counts once, however often it is executed) for the `db.client.request.query_count` histogram. It never reads
 * or stores SQL text or parameters. Registered when `metrics.instruments.doctrine` is on and doctrine/dbal is
 * installed.
 */
final class DoctrineQueryCountMiddleware implements Middleware
{
    public function __construct(
        private readonly QueryCounter $counter,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function wrap(Driver $driver): Driver
    {
        return new CountingDriver($driver, $this->counter);
    }
}

/**
 * @internal
 */
final class CountingDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly QueryCounter $counter)
    {
        parent::__construct($driver);
    }

    public function connect(
        #[SensitiveParameter]
        array $params,
    ): DriverConnection {
        $connection = parent::connect($params);

        $class = DbalCompat::execReturnsOnlyInt() ? Dbal3CountingConnection::class : Dbal4CountingConnection::class;

        return new $class($connection, $this->counter);
    }
}
