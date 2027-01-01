<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Nowo\BeaconBundle\Metrics\FirstFlushDelay;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_unique;
use function count;

#[CoversClass(FirstFlushDelay::class)]
final class FirstFlushDelayTest extends TestCase
{
    public function testTheDefaultIsSpreadOverTheInterval(): void
    {
        $delay  = new FirstFlushDelay();
        $values = [];
        for ($i = 0; $i < 200; ++$i) {
            $values[] = $value = $delay->seconds(60);
            self::assertGreaterThanOrEqual(1, $value);
            self::assertLessThanOrEqual(60, $value);
        }

        self::assertGreaterThan(5, count(array_unique($values)));
        self::assertSame(1, $delay->seconds(1));
        self::assertSame(1, $delay->seconds(0));
    }

    public function testTheInjectedSourceIsBounded(): void
    {
        self::assertSame(12, (new FirstFlushDelay(static fn (int $min, int $max): int => 12))->seconds(60));
        self::assertSame(60, (new FirstFlushDelay(static fn (int $min, int $max): int => 900))->seconds(60));
        self::assertSame(1, (new FirstFlushDelay(static fn (int $min, int $max): int => -5))->seconds(60));
    }
}
