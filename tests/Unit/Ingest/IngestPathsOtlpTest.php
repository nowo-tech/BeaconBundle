<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Ingest;

use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Ingest\IngestPaths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(IngestPaths::class)]
final class IngestPathsOtlpTest extends TestCase
{
    public function testOtlpUrlsCarryNoCredentials(): void
    {
        $dsn = (new BeaconDsnParser())->parse('https://pk:sk@beacon.example.test:9447/42');

        self::assertSame('https://beacon.example.test:9447/api/ingest/v1/42/otlp/v1/metrics', IngestPaths::otlpUrl($dsn, 'metrics', true));
        self::assertSame('https://beacon.example.test:9447/api/42/otlp/v1/traces', IngestPaths::otlpUrl($dsn, 'traces', false));
    }
}
