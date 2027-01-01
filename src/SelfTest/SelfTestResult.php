<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\SelfTest;

/**
 * Outcome of a self-test kind that returns (does not abort the request / command).
 */
final readonly class SelfTestResult
{
    /** Beacon accepted the event. */
    public const DELIVERY_SENT = 'sent';

    /** The PHP warning went through the bundle warning handler (no event id is returned synchronously). */
    public const DELIVERY_WARNING_HANDLER = 'warning_handler';

    /** The failing message was queued; the Messenger failure listener reports it once a worker consumes it. */
    public const DELIVERY_QUEUED = 'queued';

    /** The failing message was handled synchronously; the failure was captured inline. */
    public const DELIVERY_INLINE = 'inline';

    /** The client returned no event id: `before_send` dropped the event, or it could not be built or handed over. */
    public const DELIVERY_DROPPED = 'dropped';

    /** Beacon refused the event or did not answer. */
    public const DELIVERY_NOT_ACCEPTED = 'not_accepted';

    /** `transport.mode: messenger`: the event is in the queue and a worker sends it. */
    public const DELIVERY_ENVELOPE_QUEUED = 'envelope_queued';

    /** A Beacon client of the host application took the event and does not report the answer of Beacon. */
    public const DELIVERY_NOT_CONFIRMED = 'not_confirmed';

    public function __construct(
        public string $kind,
        public string $runToken,
        public ?string $eventId,
        public string $delivery,
    ) {
    }

    /**
     * @return array{kind: string, run: string, event_id: string|null, delivery: string, tag: string}
     */
    public function toArray(): array
    {
        return [
            'kind'     => $this->kind,
            'run'      => $this->runToken,
            'event_id' => $this->eventId,
            'delivery' => $this->delivery,
            'tag'      => BeaconSelfTest::TAG,
        ];
    }
}
