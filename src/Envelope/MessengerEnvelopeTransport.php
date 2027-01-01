<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use InvalidArgumentException;
use Nowo\BeaconBundle\Client\Delivery;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\HandledStamp;

use function is_object;
use function method_exists;

/**
 * Dispatches Envelope bodies onto the Symfony Messenger bus (true async / queue).
 *
 * Expects an object with `dispatch(object $message): mixed` (Symfony MessageBusInterface).
 */
final class MessengerEnvelopeTransport implements EnvelopeTransportInterface
{
    public function __construct(
        private readonly object $messageBus,
        private readonly BeaconDsn $dsn,
        private readonly ?EnvelopePause $pause = null,
    ) {
        if (!method_exists($this->messageBus, 'dispatch')) {
            throw new InvalidArgumentException('Messenger Envelope transport requires a message bus with a dispatch() method.');
        }
    }

    /**
     * {@inheritdoc}
     */
    public function send(string $envelopeBody): bool
    {
        return $this->dispatch($envelopeBody) !== null;
    }

    /**
     * Send and say what became of the Envelope: queued, or, when no transport took the message and it was handled here,
     * whether Beacon accepted it.
     *
     * @internal
     *
     * @return Delivery::*
     */
    public function sendAndReport(string $envelopeBody): string
    {
        $envelope = $this->dispatch($envelopeBody);
        $handled  = $envelope instanceof Envelope ? $envelope->last(HandledStamp::class) : null;
        if ($handled instanceof HandledStamp) {
            return $handled->getResult() === true ? Delivery::SENT : Delivery::NOT_ACCEPTED;
        }

        return $envelope === null ? Delivery::NOT_ACCEPTED : Delivery::QUEUED;
    }

    /**
     * What the bus returned (any object when it returned none); null when the Envelope was not dispatched.
     */
    private function dispatch(string $envelopeBody): ?object
    {
        if ($this->pause?->isBusy() === true) {
            // Caused by the pause's own cache call in the consumer: queueing it would cause the next one, without end.
            return null;
        }

        $envelope = $this->messageBus->dispatch(new SendBeaconEnvelopeMessage($envelopeBody, $this->pause?->isIgnored() === true));

        return is_object($envelope) ? $envelope : $this->messageBus;
    }

    /**
     * {@inheritdoc}
     */
    public function getDsn(): BeaconDsn
    {
        return $this->dsn;
    }
}
