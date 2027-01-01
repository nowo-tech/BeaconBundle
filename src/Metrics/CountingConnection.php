<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * Connection of {@see DoctrineQueryCountMiddleware}; `exec()` is in {@see Dbal3CountingConnection} and
 * {@see Dbal4CountingConnection}, whose signatures differ.
 *
 * @internal
 */
abstract class CountingConnection extends AbstractConnectionMiddleware
{
    public function __construct(DriverConnection $connection, protected readonly QueryCounter $counter)
    {
        parent::__construct($connection);
    }

    public function query(string $sql): Result
    {
        $this->counter->increment();

        return parent::query($sql);
    }

    public function prepare(string $sql): Statement
    {
        $this->counter->increment();

        return parent::prepare($sql);
    }
}
