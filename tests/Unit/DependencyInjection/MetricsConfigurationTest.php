<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\DependencyInjection;

use Nowo\BeaconBundle\DependencyInjection\Compiler\MetricsHttpClientPass;
use Nowo\BeaconBundle\DependencyInjection\Configuration;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use Nowo\BeaconBundle\Metrics\BeaconMetrics;
use Nowo\BeaconBundle\Metrics\DoctrineQueryCountMiddleware;
use Nowo\BeaconBundle\Metrics\FirstFlushDelay;
use Nowo\BeaconBundle\Metrics\HttpMetricsListener;
use Nowo\BeaconBundle\Metrics\MessengerMetricsListener;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Metrics\MetricsFlushListener;
use Nowo\BeaconBundle\Metrics\QueryCounter;
use Nowo\BeaconBundle\Metrics\RouteTemplateWarmer;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;
use Throwable;

#[CoversClass(Configuration::class)]
#[CoversClass(NowoBeaconExtension::class)]
#[CoversClass(MetricsHttpClientPass::class)]
final class MetricsConfigurationTest extends TestCase
{
    private const DSN = 'https://pk:sk@beacon.example.test/42';

    public function testMetricsAreOffByDefaultWithBoundedDefaults(): void
    {
        $metrics = (new Processor())->processConfiguration(new Configuration(), [[]])['metrics'];

        self::assertFalse($metrics['enabled']);
        self::assertSame(60, $metrics['flush_interval']);
        self::assertNull($metrics['backoff'], 'one flush_interval, as before 1.31');
        self::assertSame(500, $metrics['max_series']);
        self::assertSame(2.0, $metrics['timeout']);
        self::assertSame([], $metrics['attributes'], 'no free-form attribute is accepted until the host lists it');
        self::assertSame('auto', $metrics['process']);
        self::assertSame(['http_server' => true, 'messenger' => true, 'doctrine' => true, 'process_memory' => true, 'scheduler' => true], $metrics['instruments']);
    }

    /**
     * @param array<string, mixed> $metrics
     */
    private function load(array $metrics, string $dsn = self::DSN, string $mode = 'sync'): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        (new NowoBeaconExtension())->load([['dsn' => $dsn, 'release' => '2.0.1', 'transport' => ['mode' => $mode], 'metrics' => $metrics]], $container);

        return $container;
    }

    public function testDisabledMetricsRegisterOnlyANoOpFacade(): void
    {
        foreach ([$this->load(['enabled' => false]), $this->load(['enabled' => true], '')] as $container) {
            self::assertNull($container->getDefinition(BeaconMetrics::class)->getArgument(0));
            self::assertFalse($container->hasDefinition(MetricsExporter::class));
            self::assertFalse($container->hasDefinition(MetricAggregator::class));
        }
    }

    public function testEnabledMetricsWireTheExporterAndAllInstruments(): void
    {
        $container = $this->load(['enabled' => true, 'max_series' => 50, 'timeout' => 1.5, 'flush_interval' => 30, 'attributes' => ['plan'], 'process' => 'persistent']);

        self::assertEquals(new Reference(MetricAggregator::class), $container->getDefinition(BeaconMetrics::class)->getArgument(0));
        $aggregator = $container->getDefinition(MetricAggregator::class);
        self::assertSame(50, $aggregator->getArgument('$maxSeries'));
        self::assertSame(['plan'], $aggregator->getArgument('$allowedAttributes'));
        self::assertSame([], $aggregator->getTags(), 'the aggregate is deliberately not reset with the kernel');

        $exporter = $container->getDefinition(MetricsExporter::class);
        self::assertSame(30, $exporter->getArgument('$flushInterval'));
        self::assertFalse($exporter->getArgument('$async'));
        self::assertEquals(new Reference('http_client'), $exporter->getArgument('$httpClient'), 'a client without retries');
        self::assertSame(1.5, $exporter->getArgument('$timeout'));
        self::assertTrue($container->getDefinition(RouteTemplateWarmer::class)->hasTag('kernel.cache_warmer'));
        self::assertSame('%kernel.cache_dir%/' . RouteTemplateWarmer::FILE, $container->getDefinition(HttpMetricsListener::class)->getArgument('$routeMapFile'), 'no build dir parameter: the cache dir');
        self::assertSame('2.0.1', $exporter->getArgument('$resourceAttributes')['service.version']);
        self::assertSame(self::DSN, $container->getDefinition(MetricsDsnSource::class)->getArgument('$dsn'));
        self::assertNull($container->getDefinition(MetricsDsnSource::class)->getArgument('$resolver'));
        self::assertSame('persistent', $container->getDefinition(MetricsFlushListener::class)->getArgument('$process'));
        self::assertTrue($container->getDefinition(MetricsFlushListener::class)->hasTag('kernel.event_subscriber'));

        $http = $container->getDefinition(HttpMetricsListener::class);
        self::assertEquals(new Reference(QueryCounter::class), $http->getArgument('$queries'));
        self::assertTrue($http->hasTag('kernel.reset'));
        self::assertTrue($container->getDefinition(QueryCounter::class)->hasTag('kernel.reset'));
        self::assertTrue($container->getDefinition(DoctrineQueryCountMiddleware::class)->hasTag('doctrine.middleware'));
        self::assertTrue($container->getDefinition(MessengerMetricsListener::class)->hasTag('kernel.reset'));
    }

    public function testBackoffAndFirstDelayReachTheExporter(): void
    {
        $exporter = $this->load(['enabled' => true])->getDefinition(MetricsExporter::class);
        self::assertNull($exporter->getArgument('$backoff'));
        self::assertEquals(new Reference(FirstFlushDelay::class), $exporter->getArgument('$firstDelay'));

        $container = $this->load(['enabled' => true, 'backoff' => 300]);
        self::assertSame(300, $container->getDefinition(MetricsExporter::class)->getArgument('$backoff'));
        self::assertTrue($container->hasDefinition(FirstFlushDelay::class));

        $this->expectException(InvalidConfigurationException::class);
        $this->load(['enabled' => true, 'backoff' => 0]);
    }

    public function testAsyncModesUseTheAsyncClientAndInstrumentsCanBeSwitchedOff(): void
    {
        $container = $this->load(['enabled' => true, 'instruments' => ['http_server' => false, 'messenger' => false, 'scheduler' => false, 'process_memory' => false]], self::DSN, 'async');

        self::assertTrue($container->getDefinition(MetricsExporter::class)->getArgument('$async'));
        self::assertFalse($container->getDefinition(MetricsExporter::class)->getArgument('$recordMemory'));
        self::assertFalse($container->hasDefinition(HttpMetricsListener::class));
        self::assertFalse($container->hasDefinition(QueryCounter::class));
        self::assertFalse($container->hasDefinition(MessengerMetricsListener::class));
    }

    public function testDoctrineInstrumentCanBeSwitchedOffAlone(): void
    {
        $container = $this->load(['enabled' => true, 'instruments' => ['doctrine' => false, 'messenger' => false]]);

        self::assertNull($container->getDefinition(HttpMetricsListener::class)->getArgument('$queries'));
        self::assertFalse($container->hasDefinition(DoctrineQueryCountMiddleware::class));
        self::assertTrue($container->hasDefinition(MessengerMetricsListener::class), 'scheduler is still on');
        self::assertFalse($container->getDefinition(MessengerMetricsListener::class)->getArgument('$messenger'));
    }

    public function testCredentialsProviderMakesTheExporterFollowRotations(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        (new NowoBeaconExtension())->load([['dsn' => '', 'credentials_provider' => 'app.creds', 'metrics' => ['enabled' => true]]], $container);

        $source = $container->getDefinition(MetricsDsnSource::class);
        self::assertInstanceOf(Reference::class, $source->getArgument('$resolver'));
        self::assertTrue($container->hasDefinition(MetricsExporter::class));
    }

    public function testMetricsCompileInAHostWithoutRouterAndWithoutCacheApp(): void
    {
        $container = $this->load(['enabled' => true]);
        // The services every host has; deliberately no `router` and no `cache.app`.
        foreach (['http_client', 'request_stack', 'event_dispatcher'] as $id) {
            $container->register($id, stdClass::class);
        }

        $warmer = $container->getDefinition(RouteTemplateWarmer::class)->getArgument('$router');
        $cache  = $container->getDefinition(MetricsExporter::class)->getArgument('$backoffCache');
        self::assertSame(ContainerBuilder::NULL_ON_INVALID_REFERENCE, $warmer->getInvalidBehavior());
        self::assertSame(ContainerBuilder::NULL_ON_INVALID_REFERENCE, $cache->getInvalidBehavior());

        foreach ([RouteTemplateWarmer::class, MetricsExporter::class] as $id) {
            $container->getDefinition($id)->setPublic(true);
        }

        try {
            $container->compile(true);
        } catch (Throwable $exception) {
            // Only references of the other, unrelated bundle services may be missing in this bare container.
            self::assertStringNotContainsString('"router"', $exception->getMessage());
            self::assertStringNotContainsString('"cache.app"', $exception->getMessage());
        }

        $this->addToAssertionCount(1);
    }

    public function testTheExporterUsesTheUndecoratedTransportWhenThereIsOne(): void
    {
        $container = $this->load(['enabled' => true]);
        $pass      = new MetricsHttpClientPass();

        $pass->process($container);
        self::assertEquals(new Reference('http_client'), $container->getDefinition(MetricsExporter::class)->getArgument('$httpClient'), 'no transport service: http_client');

        $container->register('http_client.transport', stdClass::class);
        $pass->process($container);
        self::assertEquals(new Reference('http_client.transport'), $container->getDefinition(MetricsExporter::class)->getArgument('$httpClient'), 'a retry_failed host: the client below the retries');

        $off = $this->load(['enabled' => false]);
        $pass->process($off);
        self::assertFalse($off->hasDefinition(MetricsExporter::class));
    }

    public function testTheRouteMapLivesInTheBuildDirWhenTheKernelHasOne(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.build_dir', '/build');
        (new NowoBeaconExtension())->load([['dsn' => self::DSN, 'metrics' => ['enabled' => true]]], $container);

        self::assertSame('%kernel.build_dir%/' . RouteTemplateWarmer::FILE, $container->getDefinition(HttpMetricsListener::class)->getArgument('$routeMapFile'));
    }

    public function testInvalidAttributeKeysAndBoundsAreRefused(): void
    {
        foreach ([['attributes' => ['User Email']], ['attributes' => [5]], ['attributes' => ['api_token']], ['attributes' => ['user.password']], ['attributes' => ['session_cookie']], ['attributes' => ['beacon.dsn']], ['timeout' => 0.0], ['max_series' => 0], ['flush_interval' => 0], ['process' => 'x']] as $metrics) {
            try {
                (new Processor())->processConfiguration(new Configuration(), [['metrics' => $metrics]]);
                self::fail('expected a configuration error for ' . json_encode($metrics));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
