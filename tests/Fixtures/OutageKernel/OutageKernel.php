<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\OutageKernel;

use Closure;
use Monolog\Logger;
use Nowo\BeaconBundle\Client\BeaconClientInterface;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\DependencyInjection\HostNameEnvVarProcessor;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessageHandler;
use Nowo\BeaconBundle\Messenger\RemoteRetry\RemoteCommandClient;
use Nowo\BeaconBundle\Metrics\BeaconMetrics;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Monolog\BeaconMonologHandler;
use Nowo\BeaconBundle\NowoBeaconBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function sys_get_temp_dir;

/**
 * Host application whose HTTP client is {@see FakeBeacon} and whose application cache is the default filesystem pool.
 * Two kernels with the same name share the compiled container and the cache, as two processes of one host do.
 *
 * With `$failingCache`, `cache.app` is a {@see FailingCache} and the logger forwards warnings to Beacon.
 */
final class OutageKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    private const PUBLIC_IDS = [
        BeaconClientInterface::class,
        BeaconConnectionTester::class,
        BeaconMetrics::class,
        MetricsExporter::class,
        RemoteCommandClient::class,
        SendBeaconEnvelopeMessageHandler::class,
    ];

    /**
     * @param array<string, mixed> $beacon
     */
    public function __construct(private readonly string $name, private readonly array $beacon = [], private readonly bool $failingCache = false)
    {
        parent::__construct('test', false);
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
        return sys_get_temp_dir() . '/nowo-beacon-outage-kernel';
    }

    public function process(ContainerBuilder $container): void
    {
        ++FakeBeacon::$compilations; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        foreach (['http_client', 'http_client.transport'] as $id) {
            $container->setDefinition($id, (new Definition(MockHttpClient::class))->setFactory([FakeBeacon::class, 'client']));
        }

        if ($container->hasDefinition(HostNameEnvVarProcessor::class)) {
            $container->getDefinition(HostNameEnvVarProcessor::class)
                ->setArgument('$hostName', (new Definition(Closure::class))->setFactory([FakeBeacon::class, 'hostNameSource']));
        }

        if ($this->failingCache) {
            $container->setDefinition('cache.app', new Definition(FailingCache::class, [new Reference('logger')]));
        }

        foreach (self::PUBLIC_IDS as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            } elseif ($container->hasAlias($id)) {
                $container->getAlias($id)->setPublic(true);
            }
        }
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'test-only-not-a-secret',
            'test'                 => true,
            'http_method_override' => false,
            'messenger'            => [
                'default_bus' => 'messenger.bus.default',
                'buses'       => ['messenger.bus.default' => []],
            ],
        ]);
        $container->extension('nowo_beacon', $this->beacon + [
            'dsn'                          => 'https://pubkey:fixture-secret@beacon.example.invalid/7',
            'monolog_handler'              => ['enabled' => $this->failingCache, 'level' => 'warning'],
            'register_fatal_handler'       => false,
            'register_php_warning_handler' => false,
        ]);

        $services = $container->services();
        if ($this->failingCache) {
            $services->set('logger', Logger::class)->args(['app'])->call('pushHandler', [service(BeaconMonologHandler::class)])->public();
        } else {
            $services->set('logger', NullLogger::class);
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
    }
}
