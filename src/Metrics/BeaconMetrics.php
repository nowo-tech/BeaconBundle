<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

/**
 * Public metrics API (1.29.0): record application metrics that Beacon exports with the built-in instruments.
 *
 * Does nothing unless `nowo_beacon.metrics.enabled` is true and Beacon is configured. Attributes are limited to the
 * `nowo_beacon.metrics.attributes` allowlist (other keys are dropped), values are scalars cut to 128 characters, and
 * the number of distinct series is capped by `max_series` (excess is dropped and counted in `beacon.metrics.dropped`).
 * Never put a person's identifier (email, user id, IP address, token) in an attribute.
 */
final class BeaconMetrics
{
    public function __construct(
        private readonly ?MetricAggregator $aggregator = null,
    ) {
    }

    /**
     * Whether metrics are collected.
     */
    public function isEnabled(): bool
    {
        return $this->aggregator instanceof MetricAggregator;
    }

    /**
     * Adds `$value` (non-negative) to a monotonic counter.
     *
     * @param array<string, scalar> $attributes
     */
    public function counter(string $name, int|float $value = 1, array $attributes = []): void
    {
        $this->aggregator?->counter($name, (float) $value, $attributes);
    }

    /**
     * Sets a gauge to `$value`.
     *
     * @param array<string, scalar> $attributes
     */
    public function gauge(string $name, int|float $value, array $attributes = []): void
    {
        $this->aggregator?->gauge($name, (float) $value, $attributes);
    }

    /**
     * Records `$value` in a histogram with the default bounds (0.005 … 10, suited to seconds).
     *
     * @param array<string, scalar> $attributes
     */
    public function histogram(string $name, int|float $value, array $attributes = []): void
    {
        $this->aggregator?->histogram($name, (float) $value, $attributes);
    }
}
