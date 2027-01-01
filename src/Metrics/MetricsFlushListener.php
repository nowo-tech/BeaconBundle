<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Closure;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStartedEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;

use function getenv;
use function register_shutdown_function;
use function str_starts_with;

/**
 * Decides when a {@see PeriodicExporterInterface} runs: the {@see MetricsExporter} (1.29) and the usage exporter
 * (1.30, a second instance of this listener).
 *
 * - Classic process (one request or command per process): at every terminate, after the response is sent.
 * - Persistent process (FrankenPHP worker, `messenger:consume`): when `flush_interval` has passed, checked after each
 *   request / Messenger loop turn / command run inside the process (1.31), and once more when the worker stops or the
 *   process shuts down.
 *
 * It holds no request data; the exporter reads the status of async POSTs right after starting them (still after the
 * response, so the user never waits for it).
 */
final class MetricsFlushListener implements EventSubscriberInterface
{
    /** @var Closure(): bool */
    private readonly Closure $persistent;

    /** Whether a Messenger worker is running in this process: a command that ends now was started by a message. */
    private bool $inWorker = false;

    /**
     * @param (Closure(): bool)|null $persistent whether the PHP process serves many requests; injectable for tests
     * @param (Closure(callable): void)|null $registerShutdown injectable for tests
     */
    public function __construct(
        private readonly PeriodicExporterInterface $exporter,
        string $process = 'auto',
        ?Closure $persistent = null,
        private readonly ?Closure $registerShutdown = null,
    ) {
        $this->persistent = match ($process) {
            'persistent' => static fn (): bool => true,
            'classic'    => static fn (): bool => false,
            default      => $persistent ?? static fn (): bool => self::isFrankenPhpWorker(),
        };
    }

    /**
     * Whether this process is a FrankenPHP worker. Read at every call, nothing is kept. Inside the request handler
     * FrankenPHP (1.14) leaves `FRANKENPHP_WORKER` out of `$_SERVER`; the environment still has it.
     */
    private static function isFrankenPhpWorker(): bool
    {
        // @igor-ignore - Reads the process kind FrankenPHP sets, no request data.
        return isset($_SERVER['FRANKENPHP_WORKER']) || getenv('FRANKENPHP_WORKER') !== false;
    }

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::TERMINATE => ['onKernelTerminate', -2100],
            // ConsoleEvents::TERMINATE, spelled out so the listener loads without symfony/console.
            'console.terminate'       => ['onConsoleTerminate', -2100],
            WorkerStartedEvent::class => ['onWorkerStarted', -2100],
            WorkerRunningEvent::class => ['onWorkerRunning', -2100],
            WorkerStoppedEvent::class => ['onWorkerStopped', -2100],
        ];
    }

    public function onKernelTerminate(): void
    {
        if (($this->persistent)()) {
            $this->armShutdown();
            $this->flushed($this->exporter->flushIfDue());

            return;
        }
        $this->exporter->flush();
        $this->exporter->complete();
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        $name = $event->getCommand()?->getName() ?? '';
        if ($this->inWorker || str_starts_with($name, 'messenger:consume') || ($this->persistent)()) {
            // The process goes on after this command: it only exports when due; the shutdown hook exports the rest.
            $this->armShutdown();
            $this->flushed($this->exporter->flushIfDue());

            return;
        }

        $this->exporter->flush();
        $this->exporter->complete();
    }

    public function onWorkerStarted(): void
    {
        // @igor-ignore - Process lifecycle flag, no request data.
        $this->inWorker = true;
    }

    public function onWorkerRunning(): void
    {
        $this->armShutdown();
        $this->flushed($this->exporter->flushIfDue());
    }

    public function onWorkerStopped(): void
    {
        // @igor-ignore - Process lifecycle flag, no request data.
        $this->inWorker = false;
        $this->exporter->flush();
        $this->exporter->complete();
    }

    private function flushed(bool $flushed): void
    {
        if ($flushed) {
            $this->exporter->complete();
        }
    }

    private function armShutdown(): void
    {
        if (!$this->exporter->armShutdown()) {
            return;
        }

        // @igor-ignore - One shutdown hook per persistent process (armed once), it flushes the bounded aggregate.
        $register = $this->registerShutdown ?? register_shutdown_function(...);
        $register($this->exporter->shutdown(...));
    }
}
