<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

/**
 * DBAL 3: `exec()` returns `int` (the cast never changes a value there). Valid on DBAL 4 as well.
 *
 * @internal
 */
final class Dbal3CountingConnection extends CountingConnection
{
    public function exec(string $sql): int
    {
        $this->counter->increment();

        return (int) parent::exec($sql);
    }
}
