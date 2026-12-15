<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\MetricsKernel;

use ArrayObject;
use Closure;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\Metrics\BeaconMetrics;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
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
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

use function sys_get_temp_dir;

/**
 * Host app with `nowo_beacon.metrics` on: both ingest HTTP clients are a recording mock (`app.metrics_requests`
 * collects `[url, body]`), nothing leaves the process.
 */
final class MetricsKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public const PUBLIC_IDS = [BeaconMetrics::class, MetricsExporter::class, 'app.metrics_requests', BeaconFatalErrorHandler::class, BeaconPhpWarningHandler::class];

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new NowoBeaconBundle();
    }

    public function __construct()
    {
        parent::__construct('test', false);
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return sys_get_temp_dir() . '/nowo-beacon-metrics-kernel/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-beacon-metrics-kernel/log';
    }

    public function process(ContainerBuilder $container): void
    {
        foreach (['nowo.beacon.ingest_http_client', 'nowo.beacon.ingest_http_client.sync'] as $id) {
            if ($container->hasDefinition($id)) {
                $client = new Definition(MockHttpClient::class, [
                    new Reference('app.metrics_responder'),
                ]);
                $container->setDefinition($id, $client);
            }
        }

        // The exporter uses the plain framework client (no retries): replace it with the recording mock too.
        $container->getDefinition(MetricsExporter::class)->setArgument('$httpClient', new Definition(MockHttpClient::class, [new Reference('app.metrics_responder')]));

        foreach (self::PUBLIC_IDS as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            }
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('user_show', '/users/{id}')->controller(UserController::class);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'test-only-not-a-secret',
            'test'                 => true,
            'http_method_override' => false,
        ]);
        $container->extension('nowo_beacon', [
            'dsn'     => 'https://pubkey:secretkey@beacon.example.invalid/7',
            'metrics' => ['enabled' => true, 'attributes' => ['plan']],
        ]);

        $services = $container->services();
        $services->set('logger', NullLogger::class);
        $services->set(UserController::class)->public()->tag('controller.service_arguments');
        $services->set('app.metrics_requests', ArrayObject::class);
        $services->set('app.metrics_responder', Closure::class)
            ->factory([self::class, 'responder'])
            ->args([new Reference('app.metrics_requests')]);
    }

    /**
     * @param ArrayObject<int, array{string, string}> $requests
     */
    public static function responder(ArrayObject $requests): Closure
    {
        return static function (string $method, string $url, array $options) use ($requests): MockResponse {
            $requests[] = [$url, (string) $options['body']];

            return new MockResponse('', ['http_code' => 202]);
        };
    }
}
