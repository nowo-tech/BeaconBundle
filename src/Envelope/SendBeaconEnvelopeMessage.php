<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use function is_string;

/**
 * Messenger payload: raw Envelope NDJSON body to POST asynchronously via a worker.
 */
final class SendBeaconEnvelopeMessage
{
    /**
     * @param bool $ignorePause 1.31: an explicit order (`nowo:beacon:deploy`, `nowo:beacon:self-test`) that `transport.pause` does not stop
     */
    public function __construct(
        public readonly string $envelopeBody,
        public readonly bool $ignorePause = false,
    ) {
    }

    /**
     * The flag is only written when it is set, so workers of an earlier version read the usual messages unchanged.
     *
     * @return array<string, bool|string>
     */
    public function __serialize(): array
    {
        return ['envelopeBody' => $this->envelopeBody] + ($this->ignorePause ? ['ignorePause' => true] : []);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $body = $data['envelopeBody'] ?? '';

        $this->envelopeBody = is_string($body) ? $body : '';
        $this->ignorePause  = ($data['ignorePause'] ?? false) === true;
    }
}
