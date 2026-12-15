<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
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
        return new CountingConnection(parent::connect($params), $this->counter);
    }
}

/**
 * @internal
 */
final class CountingConnection extends AbstractConnectionMiddleware
{
    public function __construct(DriverConnection $connection, private readonly QueryCounter $counter)
    {
        parent::__construct($connection);
    }

    public function query(string $sql): Result
    {
        $this->counter->increment();

        return parent::query($sql);
    }

    public function exec(string $sql): int|string
    {
        $this->counter->increment();

        return parent::exec($sql);
    }

    public function prepare(string $sql): Statement
    {
        $this->counter->increment();

        return parent::prepare($sql);
    }
}
