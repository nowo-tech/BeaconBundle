<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Instrumentation;

/**
 * DBAL 4: `exec()` returns what the driver returns, a string included. Loaded only on DBAL 4.
 *
 * @internal
 */
final class Dbal4BeaconTracingConnection extends BeaconTracingConnection
{
    public function exec(string $sql): int|string
    {
        return $this->trace($sql, fn (): int|string => parent::exec($sql));
    }
}
