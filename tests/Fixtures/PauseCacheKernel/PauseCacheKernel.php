<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\PauseCacheKernel;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Nowo\BeaconBundle\NowoBeaconBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function array_values;
use function sys_get_temp_dir;

/**
 * A host whose `cache.app` is on a Doctrine DBAL connection (`framework.cache.app: cache.adapter.doctrine_dbal`).
 */
final class PauseCacheKernel extends Kernel
{
    use MicroKernelTrait;

    /**
     * @param array<string, mixed> $beacon
     */
    public function __construct(private readonly string $name, private readonly array $beacon)
    {
        parent::__construct('test', true);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new NowoBeaconBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return self::baseDir() . '/' . $this->name . '/cache';
    }

    public function getLogDir(): string
    {
        return self::baseDir() . '/' . $this->name . '/log';
    }

    public static function baseDir(): string
    {
        return sys_get_temp_dir() . '/nowo-beacon-pause-cache-kernel';
    }

    /**
     * Compiles the container of this host as the kernel does and returns the compilation log (the kernel writes it to
     * a file only in debug mode outside PHPUnit, depending on the Symfony version).
     *
     * @return list<string>
     */
    public function compilationLog(): array
    {
        $this->initializeBundles();
        $container = $this->buildContainer();
        $container->compile();

        return array_values($container->getCompiler()->getLog());
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'test-only-not-a-secret',
            'test'                 => true,
            'http_method_override' => false,
            'messenger'            => ['enabled' => false],
            'scheduler'            => ['enabled' => false],
            'cache'                => ['app' => 'cache.adapter.doctrine_dbal', 'default_doctrine_dbal_provider' => 'app.dbal'],
        ]);
        $container->extension('nowo_beacon', $this->beacon + [
            'dsn'                          => 'https://pubkey:fixture-secret@beacon.example.invalid/7',
            'register_fatal_handler'       => false,
            'register_php_warning_handler' => false,
        ]);
        $container->services()->set('app.dbal', Connection::class)
            ->factory([DriverManager::class, 'getConnection'])
            ->args([['driver' => 'pdo_sqlite', 'memory' => true]]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
