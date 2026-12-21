<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

/**
 * What {@see UsageAggregator::drain()} returns: counts per UTC hour and route name, the raw 32-byte people tokens of
 * each, and what the bounds left out.
 *
 * @internal
 */
final class UsageWindow
{
    /**
     * `$hours`: hour start (Unix seconds) => route => [ok, client_error, server_error, raw tokens]. A numeric route name
     * is an int key (PHP arrays); readers cast it back to a string.
     *
     * @param array<int, array<array-key, array{0: int, 1: int, 2: int, 3: list<string>}>> $hours
     */
    public function __construct(
        public readonly array $hours,
        public readonly int $droppedRequests,
        public readonly int $droppedTokens,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->hours === [] && $this->droppedRequests === 0 && $this->droppedTokens === 0;
    }
}
