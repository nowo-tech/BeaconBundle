<?php

declare(strict_types=1);

namespace Nowo\HealthKitBundle\Probe;

/**
 * Dev stub of nowo-tech/health-kit-bundle's probe result (same constructor and factories as 1.x).
 */
final class ProbeResult
{
    /**
     * @param array<string, bool|float|int|string|null> $data
     */
    public function __construct(
        public readonly HealthStatus $status,
        public readonly ?string $message = null,
        public readonly array $data = [],
    ) {
    }

    /**
     * @param array<string, bool|float|int|string|null> $data
     */
    public static function ok(array $data = [], ?string $message = null): self
    {
        return new self(HealthStatus::Ok, $message, $data);
    }

    /**
     * @param array<string, bool|float|int|string|null> $data
     */
    public static function degraded(string $message, array $data = []): self
    {
        return new self(HealthStatus::Degraded, $message, $data);
    }

    /**
     * @param array<string, bool|float|int|string|null> $data
     */
    public static function error(string $message, array $data = []): self
    {
        return new self(HealthStatus::Error, $message, $data);
    }
}
