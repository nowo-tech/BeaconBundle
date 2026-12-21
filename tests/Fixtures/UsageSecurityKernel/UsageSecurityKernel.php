<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageSecurityKernel;

use ArrayObject;
use Closure;
use Nowo\BeaconBundle\NowoBeaconBundle;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\UsageKernel\UsageKernel;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageExporter;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Host app with the real SecurityBundle, a lazy session firewall (Symfony's default) and native file sessions, usage
 * and people on, classic processes with the file spool (audit ZOP-M1).
 */
final class UsageSecurityKernel extends Kernel implements CompilerPassInterface
{
    use MicroKernelTrait;

    public function __construct(private readonly string $dir)
    {
        parent::__construct('test', false);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new NowoBeaconBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return $this->dir . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->dir . '/log';
    }

    public function process(ContainerBuilder $container): void
    {
        $container->getDefinition(UsageExporter::class)->setArgument('$httpClient', new Definition(MockHttpClient::class, [new Reference('app.usage_responder')]));
        // Nothing leaves the test: the error events of the 401 go to a mock too.
        $container->setDefinition('http_client', new Definition(MockHttpClient::class));
        foreach ([UsageAggregator::class, 'app.usage_requests', 'logger'] as $id) {
            $container->getDefinition($id)->setPublic(true);
        }
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->add('public_page', '/public')->controller([SecurityController::class, 'public']);
        $routes->add('private_page', '/private')->controller([SecurityController::class, 'private']);
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret'               => 'test-only-not-a-secret',
            'test'                 => true,
            'http_method_override' => false,
            'session'              => [
                'storage_factory_id' => 'session.storage.factory.native',
                'handler_id'         => 'session.handler.native_file',
                'save_path'          => $this->dir . '/sessions',
                'cookie_secure'      => false,
            ],
        ]);
        $container->extension('security', [
            'providers' => ['users' => ['id' => CountingUserProvider::class]],
            'firewalls' => [
                'main' => ['lazy' => true, 'provider' => 'users', 'custom_authenticators' => [QueryAuthenticator::class]],
            ],
            'access_control' => [['path' => '^/private', 'roles' => 'ROLE_USER']],
        ]);
        $container->extension('nowo_beacon', [
            'dsn'   => 'https://pubkey:secretkey@beacon.example.invalid/7',
            'usage' => [
                'enabled'      => true,
                'people'       => true,
                'key'          => '%env(' . UsageKernel::KEY_ENV . ')%',
                'process'      => 'classic',
                'shared_store' => 'file',
                'min_interval' => 3600,
            ],
        ]);

        $services = $container->services();
        $services->set('logger', ArrayLogger::class);
        $services->set(CountingUserProvider::class);
        $services->set(QueryAuthenticator::class);
        $services->set(SecurityController::class)->public()->autowire()->tag('controller.service_arguments');
        $services->set('app.usage_requests', ArrayObject::class);
        $services->set('app.usage_responder', Closure::class)
            ->factory([UsageKernel::class, 'responder'])
            ->args([new Reference('app.usage_requests')]);
    }
}
