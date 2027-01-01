<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Client;

use Closure;

/**
 * What became of one Envelope that a command of the bundle sent.
 *
 * @internal
 */
final readonly class Delivery
{
    /** Beacon accepted it (HTTP 2xx). */
    public const SENT = 'sent';

    /** It is in the Messenger queue; a worker sends it. */
    public const QUEUED = 'queued';

    /** Beacon refused it, did not answer, or its Envelopes are paused. */
    public const NOT_ACCEPTED = 'not_accepted';

    /** It could not be built or handed over, or `before_send` dropped it. */
    public const DROPPED = 'dropped';

    /** A client of the host application took it and does not say what Beacon answered. */
    public const NOT_CONFIRMED = 'not_confirmed';

    public function __construct(
        public ?string $eventId,
        public string $outcome,
    ) {
    }

    /**
     * Capture with any client. One of the host application only says whether it returned an event id.
     *
     * @template T of object
     *
     * @param T $client
     * @param Closure(T): ?string $capture
     */
    public static function of(object $client, Closure $capture, bool $ignorePause = false): self
    {
        if ($client instanceof ReportsDeliveryInterface) {
            return $client->deliver($capture, $ignorePause); // @phpstan-ignore argument.type (the client calls it with itself or, behind ResolvingBeaconClient, with the BeaconClient it wraps)
        }

        $eventId = $capture($client);

        return new self($eventId, $eventId === null ? self::DROPPED : self::NOT_CONFIRMED);
    }
}
