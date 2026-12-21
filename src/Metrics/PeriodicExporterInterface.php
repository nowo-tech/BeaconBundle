<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

/**
 * An exporter driven by {@see MetricsFlushListener}: the OTLP metrics exporter (1.29) and the usage exporter (1.30)
 * share the same flush, back-off and worker rules.
 *
 * Every method must never throw.
 *
 * @internal
 */
interface PeriodicExporterInterface
{
    /**
     * Exports when the flush interval has passed since the last export. Returns whether it did.
     */
    public function flushIfDue(): bool;

    /**
     * Exports now.
     */
    public function flush(): void;

    /**
     * Reads the status of the requests an export started (async exporters); a no-op otherwise.
     */
    public function complete(): void;

    /**
     * Exports what is left when a persistent process ends.
     */
    public function shutdown(): void;

    /**
     * Whether the process shutdown hook still has to be registered; true once per process.
     */
    public function armShutdown(): bool;
}
