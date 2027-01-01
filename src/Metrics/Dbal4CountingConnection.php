<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

/**
 * DBAL 4: `exec()` returns what the driver returns, a string included. Loaded only on DBAL 4.
 *
 * @internal
 */
final class Dbal4CountingConnection extends CountingConnection
{
    public function exec(string $sql): int|string
    {
        $this->counter->increment();

        return parent::exec($sql);
    }
}
