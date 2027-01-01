<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\OutageKernel;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Monolog\Logger;
use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Credentials\BeaconCredentials;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Monolog\BeaconMonologHandler;
use Nowo\BeaconBundle\NowoBeaconBundle;
use Nowo\BeaconBundle\Tests\Fixtures\Credentials\InMemoryCredentialsStore;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function sys_get_temp_dir;

/**
 * Host application for the wiring matrix: with or without Messenger, a Monolog logger that has Beacon's handler, and a
 * DBAL connection (with the pause in a pool on it). Its HTTP client is {@see FakeBeacon}.
 */
final class WiringKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    /** Service id of the cache pool on the DBAL connection. */
    public const DBAL_POOL = 'app.pause_pool';

    /** Service id of the credentials provider. */
    public const PROVIDER = 'app.beacon_credentials';

    /**
     * @param array<string, mixed> $beacon
     * @param string|null $storedDsn DSN of the credentials provider {@see PROVIDER}; '' = nothing stored, null = no provider
     */
    public function __construct(
        private readonly string $name,
        private readonly array $beacon,
        private readonly bool $messenger,
        private readonly bool $monolog,
        private readonly bool $doctrine,
        private readonly ?string $storedDsn = null,
        bool $debug = false,
    ) {
        parent::__construct('test', $debug);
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
        return sys_get_temp_dir() . '/nowo-beacon-wiring-kernel';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (['http_client', 'http_client.transport'] as $id) {
            $container->setDefinition($id, (new Definition(MockHttpClient::class))->setFactory([FakeBeacon::class, 'client']));
        }

        if ($this->monolog && $container->hasDefinition(BeaconMonologHandler::class)) {
            $container->getDefinition('logger')->addMethodCall('pushHandler', [new Reference(BeaconMonologHandler::class)]);
        }

        // The test arms the resolver as the first request, console command or worker start of a real host does.
        if ($container->hasDefinition(BeaconCredentialsResolver::class)) {
            $container->getDefinition(BeaconCredentialsResolver::class)->setPublic(true);
        }

        if ($container->hasAlias(BeaconClientInterface::class)) {
            $container->getAlias(BeaconClientInterface::class)->setPublic(true);
        } else {
            $container->getDefinition(BeaconClientInterface::class)->setPublic(true);
        }
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'test-only-not-a-secret',
            'test'                 => true,
            'http_method_override' => false,
            'messenger'            => $this->messenger ? ['default_bus' => 'messenger.bus.default', 'buses' => ['messenger.bus.default' => []]] : ['enabled' => false],
            // FrameworkBundle turns the scheduler on whenever symfony/scheduler is installed (a dev dependency here) and
            // then refuses a host without Messenger; such a host has no scheduler.
            'scheduler' => ['enabled' => $this->messenger],
        ]);
        $container->extension('nowo_beacon', $this->beacon + [
            'monolog_handler'              => ['enabled' => $this->monolog, 'level' => 'error'],
            'instrumentation'              => ['doctrine' => $this->doctrine],
            'register_fatal_handler'       => false,
            'register_php_warning_handler' => false,
        ]);

        $services = $container->services();
        $services->set('logger', $this->monolog ? Logger::class : NullLogger::class)->args($this->monolog ? ['app'] : [])->public();
        if ($this->storedDsn !== null) {
            $services->set(self::PROVIDER, InMemoryCredentialsStore::class)
                ->args([inline_service(BeaconCredentials::class)->args([$this->storedDsn])]);
        }

        if ($this->doctrine) {
            $services->set('doctrine.dbal.default_connection', Connection::class)
                ->factory([DriverManager::class, 'getConnection'])
                ->args([['driver' => 'pdo_sqlite', 'memory' => true]]);
            // As the schema tooling of a host does: symfony/cache 6.4 reads the pool before it creates its table.
            $services->set(self::DBAL_POOL, DoctrineDbalAdapter::class)->args([service('doctrine.dbal.default_connection')])->call('createTable');
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
