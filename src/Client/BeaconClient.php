<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Client;

use Closure;
use Nowo\Beacon\Breadcrumb\BreadcrumbBuffer as CoreBreadcrumbBuffer;
use Nowo\Beacon\Envelope\Envelope;
use Nowo\Beacon\Scope\Scope as CoreScope;
use Nowo\Beacon\Scrubber\PayloadScrubber;
use Nowo\Beacon\Span\SpanBuffer as CoreSpanBuffer;
use Nowo\BeaconBundle\Breadcrumb\BreadcrumbBuffer;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Envelope\AsyncEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\EnvelopeBuilder;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Envelope\EnvelopeTransport;
use Nowo\BeaconBundle\Envelope\EnvelopeTransportInterface;
use Nowo\BeaconBundle\Envelope\MessengerEnvelopeTransport;
use Nowo\BeaconBundle\Instrumentation\SpanBuffer;
use Nowo\BeaconBundle\Scope\Scope;
use Psr\Log\LoggerInterface;
use Throwable;

use function get_debug_type;
use function is_array;
use function is_callable;
use function is_string;
use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Default Beacon client: builds Envelope NDJSON and POSTs via {@see EnvelopeTransportInterface}.
 *
 * Pipeline for events and transactions: {@see EnvelopeBuilder} (beacon-php core + the bundle's message / exception /
 * URL redaction) → beacon-php's {@see PayloadScrubber} (sensitive keys in `extra`, `contexts`, `tags` and breadcrumb
 * `data`, credential headers, cookies, credential patterns and Luhn-valid card numbers in strings) → `before_send` →
 * encode → transport. The hook never sees what the scrubber removed. Deploys, check-ins, schedule catalogs and queue
 * snapshots carry metadata only and skip both.
 *
 * No capture method throws (1.31.0): when the Envelope cannot be built or handed over (a Messenger queue that is down,
 * a user provider that fails), it is dropped, one error record names the exception class and the method returns null.
 */
final class BeaconClient implements BeaconClientInterface, QueueSnapshotCapableInterface, DeployCapableInterface, CheckInCapableInterface, ReportsDeliveryInterface
{
    /** The transport is running: whatever is captured now was caused by the send itself. */
    private bool $sending = false;

    /** Set only in the copy that {@see deliver()} uses: what became of its Envelope. */
    private ?string $outcome = null;

    /**
     * @param callable(array<string, mixed>): (?array<string, mixed>)|null $beforeSend
     */
    public function __construct(
        private readonly EnvelopeTransportInterface $transport,
        private readonly EnvelopeBuilder $envelopeBuilder,
        private readonly bool $enabled = true,
        private readonly CoreBreadcrumbBuffer|BreadcrumbBuffer|null $breadcrumbBuffer = null,
        private readonly CoreScope|Scope|null $scope = null,
        private readonly CoreSpanBuffer|SpanBuffer|null $spanBuffer = null,
        private readonly mixed $beforeSend = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?EnvelopePause $pause = null,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * {@inheritdoc}
     */
    public function captureException(Throwable $throwable, array $extra = [], ?array $fingerprint = null): ?string
    {
        return $this->capture(fn (): ?string => $this->finalize($this->envelopeBuilder->eventEnvelope(
            $this->transport->getDsn(),
            $throwable->getMessage(),
            'error',
            $throwable,
            $extra,
            $fingerprint,
        )));
    }

    /**
     * {@inheritdoc}
     */
    public function captureMessage(
        string $message,
        string $level = 'error',
        array $extra = [],
        ?array $fingerprint = null,
    ): ?string {
        return $this->capture(fn (): ?string => $this->finalize($this->envelopeBuilder->eventEnvelope(
            $this->transport->getDsn(),
            $message,
            $level,
            null,
            $extra,
            $fingerprint,
        )));
    }

    /**
     * {@inheritdoc}
     */
    public function addBreadcrumb(
        string $message,
        string $category = 'default',
        string $level = 'info',
        array $data = [],
    ): void {
        $this->breadcrumbBuffer?->add($message, $category, $level, $data);
    }

    /**
     * {@inheritdoc}
     */
    public function captureTransaction(
        string $transactionName,
        float $startTimestamp,
        float $endTimestamp,
        array $spans = [],
        array $extra = [],
    ): ?string {
        return $this->capture(fn (): ?string => $this->finalize($this->envelopeBuilder->transactionEnvelope(
            $this->transport->getDsn(),
            $transactionName,
            $startTimestamp,
            $endTimestamp,
            [...($this->spanBuffer?->drain() ?? []), ...$spans],
            $extra,
        )));
    }

    /**
     * {@inheritdoc}
     *
     * Deploy markers carry only release metadata, so `before_send` is not applied.
     */
    public function captureDeploy(array $deploy): ?string
    {
        return $this->capture(fn (): string => $this->envelopeBuilder->buildDeployEnvelope($this->transport->getDsn(), $deploy));
    }

    /**
     * {@inheritdoc}
     *
     * Snapshots carry only transport names and counts, so `before_send` is not applied.
     */
    public function captureQueueSnapshot(array $transports): ?string
    {
        return $this->capture(fn (): string => $this->envelopeBuilder->buildQueueSnapshotEnvelope($this->transport->getDsn(), $transports));
    }

    /**
     * {@inheritdoc}
     *
     * Catalogs carry only schedule metadata, so `before_send` is not applied.
     */
    public function captureScheduleCatalog(array $schedules): ?string
    {
        return $this->capture(fn (): string => $this->envelopeBuilder->buildScheduleCatalogEnvelope($this->transport->getDsn(), $schedules));
    }

    /**
     * {@inheritdoc}
     *
     * Check-ins carry only run metadata, so `before_send` is not applied.
     */
    public function captureCheckIn(array $checkIn): ?string
    {
        return $this->capture(fn (): string => $this->envelopeBuilder->buildCheckInEnvelope($this->transport->getDsn(), $checkIn));
    }

    /**
     * {@inheritdoc}
     */
    public function setTag(string $key, mixed $value): void
    {
        $this->scope?->setTag($key, $value);
    }

    /**
     * {@inheritdoc}
     */
    public function setTags(array $tags): void
    {
        $this->scope?->setTags($tags);
    }

    /**
     * {@inheritdoc}
     */
    public function getTags(): array
    {
        return $this->scope?->getTags() ?? [];
    }

    /**
     * {@inheritdoc}
     */
    public function clearTags(): void
    {
        $this->scope?->clearTags();
    }

    /**
     * Parsed DSN used by the underlying transport.
     */
    public function getDsn(): BeaconDsn
    {
        return $this->transport->getDsn();
    }

    /**
     * {@inheritdoc}
     */
    public function deliver(Closure $capture, bool $ignorePause = false): Delivery
    {
        if (!$this->enabled || $this->sending) {
            return new Delivery(null, Delivery::DROPPED);
        }

        // The outcome lives in a copy, not in the shared service.
        $copy          = clone $this;
        $copy->outcome = Delivery::DROPPED;
        $run           = static fn (): ?string => $capture($copy);

        // @igor-ignore - Re-entrancy flag, true only during this call; no request, user or tenant data.
        $this->sending = true;
        try {
            $eventId = $ignorePause && $this->pause instanceof EnvelopePause ? $this->pause->ignoring($run) : $run();
        } finally {
            // @igor-ignore - Re-entrancy flag, cleared when the call ends.
            $this->sending = false;
        }

        return new Delivery($eventId, $eventId === null ? Delivery::DROPPED : $copy->outcome);
    }

    /**
     * {@inheritdoc}
     */
    public function liftPause(): void
    {
        $this->pause?->lift($this->transport->getDsn());
    }

    /**
     * {@inheritdoc}
     */
    public function forgetInterruptedSend(): void
    {
        // @igor-ignore - Clears the flag of an interrupted call; the process is ending.
        $this->sending = false;
        $this->pause?->forgetInterruptedCall();
    }

    /**
     * @return Delivery::*
     */
    private function sendAndReport(string $body): string
    {
        if ($this->transport instanceof MessengerEnvelopeTransport) {
            return $this->transport->sendAndReport($body);
        }

        $accepted = $this->transport instanceof AsyncEnvelopeTransport ? $this->transport->sendAndWait($body) : $this->transport->send($body);

        return $accepted ? Delivery::SENT : Delivery::NOT_ACCEPTED;
    }

    /**
     * Builds an Envelope, hands it to the transport and returns its event id; null when it was dropped. Never throws.
     *
     * A capture made while the transport runs is dropped: a queue that is down may log an error or raise a PHP warning,
     * and the handlers that forward those to Beacon would use the same queue again, without end.
     *
     * @param Closure(): ?string $build
     */
    private function capture(Closure $build): ?string
    {
        if (!$this->enabled || $this->sending) {
            return null;
        }

        try {
            $body = $build();
            if ($body === null) {
                return null;
            }

            // @igor-ignore - Re-entrancy flag, true only during this call; no request, user or tenant data.
            $this->sending = true;
            try {
                if ($this->outcome === null) {
                    $this->transport->send($body);
                } else {
                    // @igor-ignore - Property of the short-lived copy made by deliver(), not of the shared service.
                    $this->outcome = $this->sendAndReport($body);
                }
            } finally {
                // @igor-ignore - Re-entrancy flag, cleared when the call ends.
                $this->sending = false;
            }

            return $this->extractEventId($body);
        } catch (Throwable $exception) {
            $this->logDropped($exception);

            return null;
        }
    }

    /**
     * The class only: the message of a queue or database exception may hold a connection URL or the payload.
     */
    private function logDropped(Throwable $exception): void
    {
        // Still part of the send: a log handler of the host application that captures errors must not start another one.
        // @igor-ignore - Re-entrancy flag, true only during this call; no request, user or tenant data.
        $this->sending = true;
        try {
            $this->logger?->error('Beacon Envelope dropped: it could not be built or handed over.', [
                'reason'                            => get_debug_type($exception),
                EnvelopeTransport::LOG_CONTEXT_FLAG => true,
            ]);
        } catch (Throwable) {
            // Reporting never throws.
        } finally {
            // @igor-ignore - Re-entrancy flag, cleared when the call ends.
            $this->sending = false;
        }
    }

    /**
     * Scrubs the event/transaction payload, runs `before_send` on it and encodes the envelope. Returns null to drop
     * the send.
     */
    private function finalize(Envelope $envelope): ?string
    {
        $payload = (new PayloadScrubber())->scrub($envelope->payload);
        if (!is_callable($this->beforeSend)) {
            return EnvelopeBuilder::encode($envelope->withPayload($this->stripUserIp($payload)));
        }

        // The hook receives the payload as decoded from its JSON line (as before).
        $decoded = json_decode(EnvelopeBuilder::encodeLine($payload), true);

        try {
            $result = ($this->beforeSend)($decoded);
        } catch (Throwable) {
            // Fail soft: drop the event so a buggy hook cannot break the host app.
            return null;
        }

        if (!is_array($result)) {
            return null;
        }

        return EnvelopeBuilder::encodeLine($envelope->header) . "\n"
            . EnvelopeBuilder::encodeLine($envelope->itemHeader) . "\n"
            . json_encode($this->stripUserIp($result), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /**
     * Without `send.client`, `user.ip_address` is removed after `before_send` (as beacon-php's `IpStripper` does for
     * the user), whoever set it: `Scope::setUser()`, a user provider or the hook.
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    private function stripUserIp(array $payload): array
    {
        if (!$this->envelopeBuilder->sendsClientAddress() && isset($payload['user']) && is_array($payload['user'])) {
            unset($payload['user']['ip_address']);
        }

        return $payload;
    }

    /**
     * Reads `event_id` from the first envelope header line.
     */
    private function extractEventId(string $envelopeBody): ?string
    {
        $firstLine = strtok($envelopeBody, "\n");
        if ($firstLine === false) {
            return null;
        }

        $decoded = json_decode($firstLine, true);
        if (!is_array($decoded)) {
            return null;
        }

        $eventId = $decoded['event_id'] ?? null;

        return is_string($eventId) ? $eventId : null;
    }
}
