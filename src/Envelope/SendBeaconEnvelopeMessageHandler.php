<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Worker-side handler: POSTs queued Envelope bodies with the synchronous HTTP transport (with a credentials provider,
 * the one that follows the effective credentials).
 */
#[AsMessageHandler]
final class SendBeaconEnvelopeMessageHandler
{
    public function __construct(
        private readonly EnvelopeTransportInterface $transport,
        private readonly ?EnvelopePause $pause = null,
    ) {
    }

    /**
     * Whether Beacon accepted the Envelope (read when the message is handled inline; a worker ignores it).
     */
    public function __invoke(SendBeaconEnvelopeMessage $message): bool
    {
        $send = fn (): bool => $this->transport->send($message->envelopeBody);

        return $message->ignorePause && $this->pause instanceof EnvelopePause ? $this->pause->ignoring($send) : $send();
    }
}
