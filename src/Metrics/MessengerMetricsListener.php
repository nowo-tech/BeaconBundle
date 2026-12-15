<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Component\Messenger\Message\RedispatchMessage;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Scheduler\Messenger\ScheduledStamp;
use Symfony\Contracts\Service\ResetInterface;

use function class_exists;
use function get_debug_type;
use function microtime;

/**
 * `messenger.message.handled` / `messenger.message.failed` counters and `messenger.message.duration` histogram (seconds)
 * per message class, and `scheduler.run.duration` for scheduled messages. The only attribute is the message class (a
 * bounded set of application classes, never message content).
 */
final class MessengerMetricsListener implements EventSubscriberInterface, ResetInterface
{
    private ?float $startedAt = null;

    public function __construct(
        private readonly MetricAggregator $aggregator,
        private readonly bool $messenger = true,
        private readonly bool $scheduler = true,
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents(): array
    {
        return [
            WorkerMessageReceivedEvent::class => ['onReceived', 256],
            WorkerMessageHandledEvent::class  => ['onHandled', -1100],
            WorkerMessageFailedEvent::class   => ['onFailed', -1100],
        ];
    }

    public function onReceived(WorkerMessageReceivedEvent $event): void
    {
        $this->startedAt = microtime(true);
    }

    public function onHandled(WorkerMessageHandledEvent $event): void
    {
        $this->record($event->getEnvelope(), 'messenger.message.handled', 'handled');
    }

    public function onFailed(WorkerMessageFailedEvent $event): void
    {
        $this->record($event->getEnvelope(), 'messenger.message.failed', 'failed');
    }

    /**
     * {@inheritdoc}
     */
    public function reset(): void
    {
        $this->startedAt = null;
    }

    private function record(Envelope $envelope, string $counter, string $outcome): void
    {
        $start = $this->startedAt;
        $this->reset();

        $message = $envelope->getMessage();
        if ($message instanceof RedispatchMessage) {
            $message = $message->envelope instanceof Envelope ? $message->envelope->getMessage() : $message;
        }

        $attributes = ['messenger.message.class' => get_debug_type($message)];
        if ($this->messenger) {
            $this->aggregator->counter($counter, 1.0, $attributes, true, '{message}');
        }

        if ($start === null) {
            return;
        }

        $duration = microtime(true) - $start;
        if ($this->messenger) {
            $this->aggregator->histogram('messenger.message.duration', $duration, $attributes + ['messenger.outcome' => $outcome], true, 's');
        }

        if ($this->scheduler && class_exists(ScheduledStamp::class) && $envelope->last(ScheduledStamp::class) instanceof StampInterface) {
            $this->aggregator->histogram('scheduler.run.duration', $duration, ['scheduler.message.class' => get_debug_type($message), 'scheduler.outcome' => $outcome], true, 's');
        }
    }
}
