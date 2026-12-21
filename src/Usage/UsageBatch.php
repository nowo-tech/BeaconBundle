<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use function count;

/**
 * One batch ready to send: its id (kept on every retry), its JSON body and the entries it was built from (to split it
 * after a 413). It holds tokens, never identifiers.
 *
 * @internal
 */
final class UsageBatch
{
    /**
     * @param list<array{hour: int, route: string, ok: int, client_error: int, server_error: int, people: list<string>}> $entries base64url tokens
     */
    public function __construct(
        public readonly string $id,
        public readonly string $body,
        public readonly array $entries,
        public readonly int $droppedRequests,
        public readonly int $droppedTokens,
        public readonly int $oldestHour,
        public readonly int $attempts = 0,
    ) {
    }

    /**
     * The same batch (same id and body) after one more failed attempt.
     */
    public function attempted(): self
    {
        return new self($this->id, $this->body, $this->entries, $this->droppedRequests, $this->droppedTokens, $this->oldestHour, $this->attempts + 1);
    }

    /**
     * Number of people tokens in the batch.
     */
    public function tokenCount(): int
    {
        $count = 0;
        foreach ($this->entries as $entry) {
            $count += count($entry['people']);
        }

        return $count;
    }

    /**
     * @return array<string, int|string>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'entries' => count($this->entries), 'tokens' => $this->tokenCount(), 'attempts' => $this->attempts];
    }
}
