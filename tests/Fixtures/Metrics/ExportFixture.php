<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\Metrics;

use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Metrics\MetricPoint;
use Nowo\BeaconBundle\Metrics\OtlpMetricsEncoder;

/**
 * The recorded export (`export-v1.bin`): one OTLP/HTTP protobuf request with a counter, a gauge and a histogram, as the
 * bundle sends it. Beacon replays the same file in its own tests; regenerate with {@see build()} only when the wire
 * format changes on purpose.
 */
final class ExportFixture
{
    public const START = 1_790_000_000_000_000_000;

    public const END = 1_790_000_060_000_000_000;

    public static function path(): string
    {
        return __DIR__ . '/export-v1.bin';
    }

    /**
     * @return list<MetricPoint>
     */
    public static function points(): array
    {
        return [
            new MetricPoint(MetricPoint::HISTOGRAM, 'http.server.request.duration', 's', ['http.request.method' => 'GET', 'http.response.status_class' => '2xx', 'http.route' => '/users/{id}'], 1.25, 3, 0.25, 0.75, MetricAggregator::DURATION_BOUNDS, [0, 0, 0, 0, 0, 1, 1, 1, 0, 0, 0, 0]),
            new MetricPoint(MetricPoint::COUNTER, 'messenger.message.handled', '{message}', ['messenger.message.class' => 'App\\Message\\SendInvoice'], 7.0),
            new MetricPoint(MetricPoint::GAUGE, 'process.memory.peak', 'By', [], 33554432.0),
        ];
    }

    public static function build(): string
    {
        return (new OtlpMetricsEncoder())->encode(
            ['deployment.environment.name' => 'prod', 'host.name' => 'web-1', 'telemetry.sdk.language' => 'php', 'telemetry.sdk.name' => 'nowo-tech/beacon-bundle'],
            'nowo-tech/beacon-bundle',
            '1.29.0',
            self::START,
            self::END,
            self::points(),
        );
    }
}
