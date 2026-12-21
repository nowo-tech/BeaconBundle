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
     * @param array<int, array<string, array{0: int, 1: int, 2: int, 3: list<string>}>> $hours hour start (Unix
     *                                                                                          seconds) => route =>
     *                                                                                          [ok, client_error,
     *                                                                                          server_error, raw tokens]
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
