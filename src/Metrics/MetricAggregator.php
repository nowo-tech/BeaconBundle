<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Closure;
use Nowo\BeaconBundle\Support\SensitiveValueRedactor;

use function array_fill;
use function array_key_exists;
use function count;
use function in_array;
use function intdiv;
use function is_bool;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function max;
use function microtime;
use function min;
use function preg_match;
use function preg_replace;

/**
 * In-process aggregation of counters, gauges and histograms between two exports (delta temporality).
 *
 * Worker-safe by design: this service is the one intentional piece of state that lives across requests in a
 * persistent process, and it is bounded: at most `max_series` distinct (name, attributes) series, at most
 * {@see MAX_ATTRIBUTES} attributes of {@see MAX_VALUE_LENGTH} characters per series, and a fixed number of histogram
 * buckets. {@see drain()} empties it at every export. Observations beyond the cap, with an invalid name or with a
 * value that is not finite are dropped and counted (`beacon.metrics.dropped`). It holds numbers and short attribute
 * strings only, never a request, a user or a secret, and is deliberately not tagged `kernel.reset`.
 *
 * Attributes: a caller outside the bundle (`BeaconMetrics`) may only use keys of the configured allowlist; values are
 * scalars, redacted like any other free text and cut to {@see MAX_VALUE_LENGTH} characters. The built-in
 * instruments pass `$trusted = true` for their own fixed keys.
 */
final class MetricAggregator
{
    public const MAX_ATTRIBUTES = 8;

    public const MAX_VALUE_LENGTH = 128;

    /** 1 / RESERVED_DIVISOR of `max_series` is kept for series with application attributes (`BeaconMetrics`). */
    public const RESERVED_DIVISOR = 5;

    /** Default histogram bounds, seconds. */
    public const DURATION_BOUNDS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];

    /** Bounds for counts per request. */
    public const COUNT_BOUNDS = [0.0, 1.0, 2.0, 5.0, 10.0, 20.0, 50.0, 100.0, 200.0, 500.0];

    private const NAME_PATTERN = '/^[A-Za-z][A-Za-z0-9_.\-]{0,127}$/';

    /**
     * @var array<string, array{kind: 'counter'|'gauge'|'histogram', name: string, unit: string, attributes: array<string, string>, value: float, count: int, min: float, max: float, bounds: list<float>, buckets: list<int>}>
     */
    private array $series = [];

    private int $dropped = 0;

    private float $windowStart;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param list<string> $allowedAttributes keys accepted from untrusted callers
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     */
    public function __construct(
        private readonly int $maxSeries = 500,
        private readonly array $allowedAttributes = [],
        ?Closure $now = null,
    ) {
        $this->now         = $now ?? static fn (): float => microtime(true);
        $this->windowStart = ($this->now)();
    }

    /**
     * Adds `$value` (non-negative) to a monotonic delta counter.
     *
     * @param array<string, mixed> $attributes
     */
    public function counter(string $name, float $value, array $attributes = [], bool $trusted = false, string $unit = ''): void
    {
        if ($value < 0) {
            // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
            ++$this->dropped;

            return;
        }

        $this->record(MetricPoint::COUNTER, $name, $unit, $value, $attributes, $trusted, []);
    }

    /**
     * Sets a gauge (the last value of the window wins).
     *
     * @param array<string, mixed> $attributes
     */
    public function gauge(string $name, float $value, array $attributes = [], bool $trusted = false, string $unit = ''): void
    {
        $this->record(MetricPoint::GAUGE, $name, $unit, $value, $attributes, $trusted, []);
    }

    /**
     * Records one observation in an explicit-bucket histogram. The bounds of a series are fixed by its first
     * observation.
     *
     * @param array<string, mixed> $attributes
     * @param list<float> $bounds ascending upper bounds
     */
    public function histogram(string $name, float $value, array $attributes = [], bool $trusted = false, string $unit = '', array $bounds = self::DURATION_BOUNDS): void
    {
        $this->record(MetricPoint::HISTOGRAM, $name, $unit, $value, $attributes, $trusted, $bounds);
    }

    /**
     * Number of series currently held.
     */
    public function seriesCount(): int
    {
        return count($this->series);
    }

    /**
     * Returns the window and starts the next one (delta temporality): series and the dropped counter are emptied.
     */
    public function drain(): MetricSnapshot
    {
        $end    = ($this->now)();
        $points = [];
        foreach ($this->series as $series) {
            $points[] = new MetricPoint(
                $series['kind'],
                $series['name'],
                $series['unit'],
                $series['attributes'],
                $series['value'],
                $series['count'],
                $series['min'],
                $series['max'],
                $series['bounds'],
                $series['buckets'],
            );
        }

        $snapshot = new MetricSnapshot($points, $this->dropped, self::nanos($this->windowStart), self::nanos($end));

        // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
        $this->series = [];
        // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
        $this->dropped = 0;
        // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
        $this->windowStart = $end;

        return $snapshot;
    }

    /**
     * Unix seconds as nanoseconds (microsecond resolution).
     */
    public static function nanos(float $seconds): int
    {
        return (int) ($seconds * 1_000_000) * 1000;
    }

    /**
     * @param 'counter'|'gauge'|'histogram' $kind
     * @param array<string, mixed> $attributes
     * @param list<float> $bounds
     */
    private function record(string $kind, string $name, string $unit, float $value, array $attributes, bool $trusted, array $bounds): void
    {
        if (preg_match(self::NAME_PATTERN, $name) !== 1 || !is_finite($value)) {
            // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
            ++$this->dropped;

            return;
        }

        $clean = $this->sanitize($attributes, $trusted);
        $key   = $kind . '|' . $name . '|' . json_encode($clean);
        if (!array_key_exists($key, $this->series)) {
            // Built-in instruments (trusted) leave a fifth of the cap to application metrics, so anonymous traffic
            // (routes, message classes) cannot crowd them out.
            $limit = $trusted ? $this->maxSeries - intdiv($this->maxSeries, self::RESERVED_DIVISOR) : $this->maxSeries;
            if (count($this->series) >= $limit) {
                // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
                ++$this->dropped;

                return;
            }

            // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
            $this->series[$key] = [
                'kind'       => $kind,
                'name'       => $name,
                'unit'       => $unit,
                'attributes' => $clean,
                'value'      => 0.0,
                'count'      => 0,
                'min'        => $value,
                'max'        => $value,
                'bounds'     => $bounds,
                'buckets'    => $kind === MetricPoint::HISTOGRAM ? array_fill(0, count($bounds) + 1, 0) : [],
            ];
        }

        $series = &$this->series[$key];
        if ($kind === MetricPoint::GAUGE) {
            $series['value'] = $value;

            return;
        }

        if ($kind === MetricPoint::COUNTER) {
            $series['value'] += $value;

            return;
        }

        $series['value'] += $value;
        ++$series['count'];
        $series['min'] = min($series['min'], $value);
        $series['max'] = max($series['max'], $value);
        $slot          = count($series['bounds']);
        foreach ($series['bounds'] as $index => $bound) {
            if ($value <= $bound) {
                $slot = $index;
                break;
            }
        }

        ++$series['buckets'][$slot];
    }

    /**
     * Free text from outside the bundle: secrets are redacted as in every other Beacon payload, e-mail addresses too.
     */
    private function scrub(string $text): string
    {
        $redacted = SensitiveValueRedactor::redactMessage($text);

        return preg_replace('/[^\s@]+@[^\s@]+\.[^\s@]+/u', SensitiveValueRedactor::FILTERED, $redacted) ?? SensitiveValueRedactor::FILTERED;
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return array<string, string>
     */
    private function sanitize(array $attributes, bool $trusted): array
    {
        $clean = [];
        foreach ($attributes as $key => $value) {
            if (count($clean) >= self::MAX_ATTRIBUTES) {
                break;
            }

            $key = (string) $key;
            if (!$trusted && !in_array($key, $this->allowedAttributes, true)) {
                continue;
            }

            if (is_bool($value)) {
                $text = $value ? 'true' : 'false';
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $text = (string) $value;
            } else {
                continue;
            }

            $text = $trusted ? $text : $this->scrub($text);
            if (preg_match('/\A.{0,' . self::MAX_VALUE_LENGTH . '}/su', $text, $matches) !== 1) {
                continue;
            }

            $clean[$key] = $matches[0];
        }

        ksort($clean);

        return $clean;
    }
}
