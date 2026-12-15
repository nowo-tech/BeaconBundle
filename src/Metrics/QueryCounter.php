<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Counts the SQL statements of the current unit of work (request); emptied by `kernel.reset` and at every request
 * start.
 *
 * @internal
 */
final class QueryCounter implements ResetInterface
{
    private int $count = 0;

    public function increment(): void
    {
        ++$this->count;
    }

    public function count(): int
    {
        return $this->count;
    }

    /**
     * {@inheritdoc}
     */
    public function reset(): void
    {
        $this->count = 0;
    }
}
