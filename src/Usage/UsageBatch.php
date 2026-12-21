<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use function is_array;
use function is_int;
use function is_string;
use function preg_match;

/**
 * One batch ready to send: its id (kept on every retry), its JSON body, its oldest hour and the failed attempts so far.
 * It holds tokens, never identifiers. {@see toArray()} / {@see fromArray()} carry it through a shared spool.
 *
 * @internal
 */
final class UsageBatch
{
    public function __construct(
        public readonly string $id,
        public readonly string $body,
        public readonly int $oldestHour,
        public readonly int $tokens = 0,
        public readonly int $attempts = 0,
    ) {
    }

    /**
     * The same batch (same id and body) after one more failed attempt.
     */
    public function attempted(): self
    {
        return new self($this->id, $this->body, $this->oldestHour, $this->tokens, $this->attempts + 1);
    }

    /**
     * @return array{id: string, body: string, oldest_hour: int, tokens: int, attempts: int}
     */
    public function toArray(): array
    {
        return ['id' => $this->id, 'body' => $this->body, 'oldest_hour' => $this->oldestHour, 'tokens' => $this->tokens, 'attempts' => $this->attempts];
    }

    /**
     * A batch read back from a spool, or null when the data is not one.
     */
    public static function fromArray(mixed $data): ?self
    {
        if (!is_array($data)
            || !is_string($data['id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $data['id']) !== 1
            || !is_string($data['body'] ?? null) || $data['body'] === ''
            || !is_int($data['oldest_hour'] ?? null) || !is_int($data['tokens'] ?? null) || !is_int($data['attempts'] ?? null)) {
            return null;
        }

        return new self($data['id'], $data['body'], $data['oldest_hour'], $data['tokens'], $data['attempts']);
    }

    /**
     * @return array<string, int|string>
     */
    public function __debugInfo(): array
    {
        return ['id' => $this->id, 'tokens' => $this->tokens, 'attempts' => $this->attempts];
    }
}
