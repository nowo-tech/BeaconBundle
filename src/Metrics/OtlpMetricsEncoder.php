<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use InvalidArgumentException;

use function array_values;
use function chr;
use function implode;
use function pack;
use function strlen;

/**
 * Hand-written protobuf encoder for the OTLP `ExportMetricsServiceRequest` (opentelemetry/proto/collector/metrics/v1):
 * one resource, one instrumentation scope, delta temporality. No protobuf runtime is needed.
 *
 * Field numbers follow opentelemetry-proto 1.x: Metric (name 1, unit 3, gauge 5, sum 7, histogram 9), Sum
 * (data_points 1, aggregation_temporality 2, is_monotonic 3), Histogram (data_points 1, aggregation_temporality 2),
 * NumberDataPoint (start 2, time 3, as_double 4, attributes 7), HistogramDataPoint (start 2, time 3, count 4, sum 5,
 * bucket_counts 6, explicit_bounds 7, attributes 9, min 11, max 12).
 *
 * @internal
 */
final class OtlpMetricsEncoder
{
    public const TEMPORALITY_DELTA = 1;

    /**
     * @param array<string, string> $resourceAttributes
     * @param list<MetricPoint> $points
     */
    public function encode(array $resourceAttributes, string $scopeName, string $scopeVersion, int $startNanos, int $endNanos, array $points): string
    {
        $metrics = '';
        foreach ($this->group($points) as $group) {
            $metrics .= $this->message(2, $this->metric($group, $startNanos, $endNanos));
        }

        $scope        = $this->string(1, $scopeName) . $this->string(2, $scopeVersion);
        $scopeMetrics = $this->message(1, $scope) . $metrics;

        $resource = '';
        foreach ($resourceAttributes as $key => $value) {
            $resource .= $this->message(1, $this->keyValue($key, $value));
        }

        $resourceMetrics = $this->message(1, $resource) . $this->message(2, $scopeMetrics);

        return $this->message(1, $resourceMetrics);
    }

    /**
     * Points of the same instrument share one Metric message.
     *
     * @param list<MetricPoint> $points
     *
     * @return list<non-empty-list<MetricPoint>>
     */
    private function group(array $points): array
    {
        $groups = [];
        foreach ($points as $point) {
            $groups[$point->kind . '|' . $point->name . '|' . $point->unit][] = $point;
        }

        return array_values($groups);
    }

    /**
     * @param non-empty-list<MetricPoint> $group
     */
    private function metric(array $group, int $start, int $end): string
    {
        $first = $group[0];
        $body  = $this->string(1, $first->name);
        if ($first->unit !== '') {
            $body .= $this->string(3, $first->unit);
        }

        $dataPoints = '';
        foreach ($group as $point) {
            $dataPoints .= $this->message(1, $point->kind === MetricPoint::HISTOGRAM
                ? $this->histogramPoint($point, $start, $end)
                : $this->numberPoint($point, $start, $end));
        }

        return $body . match ($first->kind) {
            MetricPoint::GAUGE   => $this->message(5, $dataPoints),
            MetricPoint::COUNTER => $this->message(7, $dataPoints . $this->varintField(2, self::TEMPORALITY_DELTA) . $this->varintField(3, 1)),
            default              => $this->message(9, $dataPoints . $this->varintField(2, self::TEMPORALITY_DELTA)),
        };
    }

    private function numberPoint(MetricPoint $point, int $start, int $end): string
    {
        return $this->fixed64(2, $start)
            . $this->fixed64(3, $end)
            . $this->double(4, $point->value)
            . $this->attributes(7, $point->attributes);
    }

    private function histogramPoint(MetricPoint $point, int $start, int $end): string
    {
        $buckets = '';
        foreach ($point->buckets as $bucket) {
            $buckets .= pack('P', $bucket);
        }

        $bounds = '';
        foreach ($point->bounds as $bound) {
            $bounds .= pack('e', $bound);
        }

        return $this->fixed64(2, $start)
            . $this->fixed64(3, $end)
            . $this->fixed64(4, $point->count)
            . $this->double(5, $point->value)
            . $this->message(6, $buckets)
            . $this->message(7, $bounds)
            . $this->attributes(9, $point->attributes)
            . $this->double(11, $point->min)
            . $this->double(12, $point->max);
    }

    /**
     * @param array<string, string> $attributes
     */
    private function attributes(int $field, array $attributes): string
    {
        $out = '';
        foreach ($attributes as $key => $value) {
            $out .= $this->message($field, $this->keyValue((string) $key, $value));
        }

        return $out;
    }

    private function keyValue(string $key, string $value): string
    {
        return $this->string(1, $key) . $this->message(2, $this->string(1, $value));
    }

    private function message(int $field, string $payload): string
    {
        return $this->tag($field, 2) . $this->varint(strlen($payload)) . $payload;
    }

    private function string(int $field, string $value): string
    {
        return $this->message($field, $value);
    }

    private function varintField(int $field, int $value): string
    {
        return $this->tag($field, 0) . $this->varint($value);
    }

    private function fixed64(int $field, int $value): string
    {
        return $this->tag($field, 1) . pack('P', $value);
    }

    private function double(int $field, float $value): string
    {
        return $this->tag($field, 1) . pack('e', $value);
    }

    private function tag(int $field, int $wireType): string
    {
        return $this->varint(($field << 3) | $wireType);
    }

    private function varint(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('A protobuf varint here is never negative.');
        }

        $bytes = [];
        while ($value >= 0x80) {
            $bytes[] = chr(($value & 0x7F) | 0x80);
            $value >>= 7;
        }

        $bytes[] = chr($value);

        return implode('', $bytes);
    }
}
