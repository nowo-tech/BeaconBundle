<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageKernel;

use ArrayObject;
use Closure;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\NowoBeaconBundle;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageExporter;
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
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

use function sys_get_temp_dir;

/**
 * Host app with `nowo_beacon.usage` and `people` on, a token set per request by {@see TestFirewall}, a person filter
 * that refuses `robot@…` and a recording HTTP client (`app.usage_requests` collects `[url, body]`).
 */
final class UsageKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public const KEY_ENV = 'BEACON_USAGE_KEY_TEST';

    public const PUBLIC_IDS = [UsageExporter::class, UsageAggregator::class, 'app.usage_requests', 'logger', 'security.token_storage', BeaconFatalErrorHandler::class, BeaconPhpWarningHandler::class];

    public function __construct(private readonly string $process = 'classic')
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
        return sys_get_temp_dir() . '/nowo-beacon-usage-kernel-' . $this->process . '/cache';
    }

    public function getLogDir(): string
    {
        return sys_get_temp_dir() . '/nowo-beacon-usage-kernel-' . $this->process . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(UsageExporter::class)->setArgument('$httpClient', new Definition(MockHttpClient::class, [new Reference('app.usage_responder')]));
        foreach (self::PUBLIC_IDS as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setPublic(true);
            }
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('invoice_show', '/invoices/{id}')->controller([UsageController::class, 'show']);
        $routes->add('boom', '/boom')->controller([UsageController::class, 'boom']);
        $routes->add('forward', '/forward')->controller([UsageController::class, 'forward']);
        $routes->add('ingest_ping', '/ingest/ping')->controller([UsageController::class, 'show'])->defaults(['id' => '0']);
        $routes->add('health', '/health')->controller([UsageController::class, 'show'])->defaults(['id' => '0']);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'test-only-not-a-secret',
            'test'                 => true,
            'http_method_override' => false,
        ]);
        $container->extension('nowo_beacon', [
            'dsn'           => 'https://pubkey:secretkey@beacon.example.invalid/7',
            'ignore_routes' => ['ingest_'],
            'usage'         => [
                'enabled'       => true,
                'people'        => true,
                'key'           => '%env(' . self::KEY_ENV . ')%',
                'person_filter' => RobotFilter::class,
                'process'       => $this->process,
                'shared_store'  => 'file',
            ],
        ]);

        $services = $container->services();
        $services->set('logger', ArrayLogger::class);
        $services->set('security.token_storage', TokenStorage::class)->tag('kernel.reset', ['method' => 'reset']);
        $services->set(RobotFilter::class);
        $services->set(TestFirewall::class)->args([new Reference('security.token_storage')])->tag('kernel.event_subscriber');
        $services->set(UsageController::class)->public()->args([new Reference('http_kernel')])->tag('controller.service_arguments');
        $services->set('app.usage_requests', ArrayObject::class);
        $services->set('app.usage_responder', Closure::class)
            ->factory([self::class, 'responder'])
            ->args([new Reference('app.usage_requests')]);
    }

    /**
     * @param ArrayObject<int, array{string, string}> $requests
     */
    public static function responder(ArrayObject $requests): Closure
    {
        return static function (string $method, string $url, array $options) use ($requests): MockResponse {
            $requests[] = [$url, (string) $options['body']];

            return new MockResponse('{"accepted":1,"duplicate":false}', ['http_code' => 200]);
        };
    }
}
