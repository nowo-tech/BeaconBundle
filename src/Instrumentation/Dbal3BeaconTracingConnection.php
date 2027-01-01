<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Instrumentation;

/**
 * DBAL 3: `exec()` returns `int` (the cast never changes a value there). Valid on DBAL 4 as well.
 *
 * @internal
 */
final class Dbal3BeaconTracingConnection extends BeaconTracingConnection
{
    public function exec(string $sql): int
    {
        return $this->trace($sql, fn (): int => (int) parent::exec($sql));
    }
}
