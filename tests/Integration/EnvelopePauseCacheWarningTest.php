<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use Nowo\BeaconBundle\DependencyInjection\Compiler\EnvelopePauseCachePass;
use Nowo\BeaconBundle\Tests\Fixtures\PauseCacheKernel\PauseCacheKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

use function bin2hex;
use function implode;
use function random_bytes;
use function str_contains;

/**
 * ZVQ L1 in a real kernel: FrameworkBundle with `cache.app` on Doctrine DBAL writes the warning to the container
 * compilation log, unless `transport.pause.cache` names a pool.
 */
#[CoversClass(EnvelopePauseCachePass::class)]
final class EnvelopePauseCacheWarningTest extends TestCase
{
    private string $name = '';

    protected function tearDown(): void
    {
        (new Filesystem())->remove(PauseCacheKernel::baseDir() . '/' . $this->name);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, bool}>
     */
    public static function configurations(): iterable
    {
        yield 'pool left out' => [[], true];
        yield 'cache.app named' => [['transport' => ['pause' => ['cache' => 'cache.app']]], false];
        yield 'another pool' => [['transport' => ['pause' => ['cache' => 'cache.system']]], false];
        yield 'pause off' => [['transport' => ['pause' => false]], false];
    }

    /**
     * @param array<string, mixed> $beacon
     */
    #[DataProvider('configurations')]
    public function testTheCompilationLogWarnsAboutADbalCacheApp(array $beacon, bool $warns): void
    {
        $this->name = bin2hex(random_bytes(6));
        $log        = implode("\n", (new PauseCacheKernel($this->name, $beacon))->compilationLog());
        self::assertSame($warns, str_contains($log, 'EnvelopePauseCachePass: nowo_beacon: the pause of the Envelopes uses "cache.app", a Symfony\Component\Cache\Adapter\DoctrineDbalAdapter'), $log);
        self::assertStringNotContainsString('fixture-secret', $log);
    }
}
