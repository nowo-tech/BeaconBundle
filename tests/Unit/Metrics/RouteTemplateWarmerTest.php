<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Metrics;

use Nowo\BeaconBundle\Metrics\RouteTemplateWarmer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;

use function bin2hex;
use function file_put_contents;
use function fileperms;
use function is_dir;
use function is_file;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

#[CoversClass(RouteTemplateWarmer::class)]
final class RouteTemplateWarmerTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/beacon-warmer-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ([$this->dir . '/sub/routes.php', $this->dir . '/blocker'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        foreach ([$this->dir . '/sub/routes.php', $this->dir . '/sub', $this->dir] as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            }
        }
    }

    private function router(): RouterInterface
    {
        $collection = new RouteCollection();
        $collection->add('user_show', new Route('/users/{id}'));
        $collection->add('home', new Route('/'));
        $router = $this->createStub(RouterInterface::class);
        $router->method('getRouteCollection')->willReturn($collection);

        return $router;
    }

    public function testWritesTheNameToTemplateMapAtomically(): void
    {
        $file   = $this->dir . '/sub/routes.php';
        $warmer = new RouteTemplateWarmer($this->router(), $file);

        self::assertFalse($warmer->isOptional());
        self::assertSame([$file], $warmer->warmUp($this->dir));
        self::assertSame(['user_show' => '/users/{id}', 'home' => '/'], include $file);
        self::assertSame([$file], $warmer->warmUp($this->dir), 'warming twice replaces the file');
        self::assertNotSame(0, fileperms($file) & 0o044, 'readable by the web user, not tempnam\'s 0600');
    }

    public function testWithoutARouterNothingIsWritten(): void
    {
        $file = $this->dir . '/sub/routes.php';

        self::assertSame([], (new RouteTemplateWarmer(null, $file))->warmUp($this->dir));
        self::assertFileDoesNotExist($file);
    }

    public function testAnUnwritableTargetIsSkippedWithoutThrowing(): void
    {
        mkdir($this->dir);
        file_put_contents($this->dir . '/blocker', 'x');

        self::assertSame([], (new RouteTemplateWarmer($this->router(), $this->dir . '/blocker/routes.php'))->warmUp($this->dir), 'the directory cannot be created');

        mkdir($this->dir . '/sub/routes.php', 0o775, true);
        self::assertSame([], (new RouteTemplateWarmer($this->router(), $this->dir . '/sub/routes.php'))->warmUp($this->dir), 'the target is a directory: the rename fails');
    }
}
