<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use InvalidArgumentException;
use Nowo\BeaconBundle\Metrics\MetricPoint;
use Nowo\BeaconBundle\Metrics\OtlpMetricsEncoder;
use Nowo\BeaconBundle\Tests\Fixtures\Metrics\ExportFixture;
use Nowo\BeaconBundle\Tests\Fixtures\Metrics\ProtobufReader as P;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

use function file_get_contents;
use function strlen;

#[CoversClass(OtlpMetricsEncoder::class)]
final class OtlpMetricsEncoderTest extends TestCase
{
    public function testRecordedFixtureIsStable(): void
    {
        $recorded = file_get_contents(ExportFixture::path());

        self::assertIsString($recorded);
        self::assertSame($recorded, ExportFixture::build(), 'the wire format changed: regenerate the fixture on purpose and tell Beacon');
    }

    public function testRequestStructureFollowsTheOtlpMetricsProto(): void
    {
        $request = ExportFixture::build();

        $resourceMetrics = P::first($request, 1);
        self::assertIsString($resourceMetrics);
        self::assertCount(1, P::all($request, 1));

        $resource = P::first($resourceMetrics, 1);
        self::assertIsString($resource);
        $keys = [];
        foreach (P::all($resource, 1) as $kv) {
            $keys[(string) P::first((string) $kv, 1)] = (string) P::first((string) P::first((string) $kv, 2), 1);
        }

        self::assertSame('prod', $keys['deployment.environment.name']);
        self::assertSame('php', $keys['telemetry.sdk.language']);

        $scopeMetrics = P::first($resourceMetrics, 2);
        self::assertIsString($scopeMetrics);
        $scope = P::first($scopeMetrics, 1);
        self::assertSame('nowo-tech/beacon-bundle', P::first((string) $scope, 1));
        self::assertSame('1.29.0', P::first((string) $scope, 2));

        $metrics = P::all($scopeMetrics, 2);
        self::assertCount(3, $metrics);
        self::assertSame('http.server.request.duration', P::first((string) $metrics[0], 1));
        self::assertSame('s', P::first((string) $metrics[0], 3));
    }

    public function testHistogramDataPoint(): void
    {
        $metric    = $this->metric(0);
        $histogram = P::first($metric, 9);
        self::assertIsString($histogram);
        self::assertSame(OtlpMetricsEncoder::TEMPORALITY_DELTA, P::first($histogram, 2));

        $point = P::first($histogram, 1);
        self::assertIsString($point);
        self::assertSame(ExportFixture::START, P::fixed64((string) P::first($point, 2)));
        self::assertSame(ExportFixture::END, P::fixed64((string) P::first($point, 3)));
        self::assertSame(3, P::fixed64((string) P::first($point, 4)));
        self::assertSame(1.25, P::double((string) P::first($point, 5)));
        self::assertSame(0.25, P::double((string) P::first($point, 11)));
        self::assertSame(0.75, P::double((string) P::first($point, 12)));
        self::assertSame(12 * 8, strlen((string) P::first($point, 6)), 'bucket_counts: packed fixed64');
        self::assertSame(11 * 8, strlen((string) P::first($point, 7)), 'explicit_bounds: packed double');

        $attributes = [];
        foreach (P::all($point, 9) as $kv) {
            $attributes[(string) P::first((string) $kv, 1)] = (string) P::first((string) P::first((string) $kv, 2), 1);
        }

        self::assertSame(['http.request.method' => 'GET', 'http.response.status_class' => '2xx', 'http.route' => '/users/{id}'], $attributes);
    }

    public function testCounterIsADeltaMonotonicSum(): void
    {
        $sum = P::first($this->metric(1), 7);
        self::assertIsString($sum);
        self::assertSame(OtlpMetricsEncoder::TEMPORALITY_DELTA, P::first($sum, 2));
        self::assertSame(1, P::first($sum, 3), 'is_monotonic');

        $point = P::first($sum, 1);
        self::assertSame(7.0, P::double((string) P::first((string) $point, 4)));
        $kv = P::first((string) $point, 7);
        self::assertSame('messenger.message.class', P::first((string) $kv, 1));
    }

    public function testGaugeHasNoTemporality(): void
    {
        $gauge = P::first($this->metric(2), 5);
        self::assertIsString($gauge);
        self::assertNull(P::first($gauge, 2));
        self::assertSame(33554432.0, P::double((string) P::first((string) P::first($gauge, 1), 4)));
        self::assertSame('By', P::first($this->metric(2), 3));
    }

    public function testPointsOfOneInstrumentShareOneMetricAndUnitIsOptional(): void
    {
        $points = [
            new MetricPoint(MetricPoint::COUNTER, 'a', '', ['k' => 'x'], 1.0),
            new MetricPoint(MetricPoint::COUNTER, 'a', '', ['k' => 'y'], 2.0),
        ];

        $request      = (new OtlpMetricsEncoder())->encode([], 's', 'v', 1, 2, $points);
        $scopeMetrics = (string) P::first((string) P::first($request, 1), 2);
        $metrics      = P::all($scopeMetrics, 2);

        self::assertCount(1, $metrics);
        self::assertNull(P::first((string) $metrics[0], 3));
        self::assertCount(2, P::all((string) P::first((string) $metrics[0], 7), 1));
    }

    public function testLargeValuesUseMultiByteVarints(): void
    {
        $label   = str_repeat('x', 300);
        $request = (new OtlpMetricsEncoder())->encode([], 's', 'v', 1, 2, [new MetricPoint(MetricPoint::GAUGE, 'g', '', ['k' => $label], 1.0)]);

        $metric = (string) P::first((string) P::first((string) P::first($request, 1), 2), 2);
        $kv     = P::first((string) P::first((string) P::first($metric, 5), 1), 7);
        self::assertSame($label, P::first((string) P::first((string) $kv, 2), 1));
    }

    public function testTheVarintEncoderRefusesNegativeValues(): void
    {
        $method = new ReflectionMethod(OtlpMetricsEncoder::class, 'varint');

        $this->expectException(InvalidArgumentException::class);
        $method->invoke(new OtlpMetricsEncoder(), -1);
    }

    private function metric(int $index): string
    {
        $scopeMetrics = (string) P::first((string) P::first(ExportFixture::build(), 1), 2);

        return (string) P::all($scopeMetrics, 2)[$index];
    }
}
