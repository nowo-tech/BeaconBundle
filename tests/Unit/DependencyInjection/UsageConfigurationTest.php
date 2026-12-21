<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\DependencyInjection;

use Nowo\BeaconBundle\DependencyInjection\Compiler\MetricsHttpClientPass;
use Nowo\BeaconBundle\DependencyInjection\Compiler\UsageTokenStoragePass;
use Nowo\BeaconBundle\DependencyInjection\Configuration;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use Nowo\BeaconBundle\Metrics\MetricsFlushListener;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageExporter;
use Nowo\BeaconBundle\Usage\UsageKey;
use Nowo\BeaconBundle\Usage\UsageListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function str_starts_with;

#[CoversClass(Configuration::class)]
#[CoversClass(NowoBeaconExtension::class)]
#[CoversClass(MetricsHttpClientPass::class)]
#[CoversClass(UsageTokenStoragePass::class)]
final class UsageConfigurationTest extends TestCase
{
    private const DSN = 'https://pk:sk@beacon.example.test/42';

    public function testUsageIsOffByDefaultWithTheContractBounds(): void
    {
        $usage = (new Processor())->processConfiguration(new Configuration(), [[]])['usage'];

        self::assertSame([
            'enabled'        => false,
            'people'         => false,
            'key'            => null,
            'person_filter'  => null,
            'flush_interval' => 300,
            'process'        => 'auto',
            'timeout'        => 2.0,
            'max_routes'     => 2000,
            'max_people'     => 20000,
        ], $usage);
    }

    /**
     * @param array<string, mixed> $usage
     * @param array<string, mixed> $extra
     */
    private function load(array $usage, string $dsn = self::DSN, ?ContainerBuilder $container = null, array $extra = []): ContainerBuilder
    {
        $container ??= new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        (new NowoBeaconExtension())->load([['dsn' => $dsn, 'release' => '2.0.1', 'usage' => $usage, ...$extra]], $container);

        return $container;
    }

    private static function env(ContainerBuilder $container, string $name): string
    {
        $placeholder = $container->getParameterBag()->get('env(' . $name . ')');
        self::assertIsString($placeholder);

        return $placeholder;
    }

    public function testNothingOfUsageExistsUnlessEnabledWithADsn(): void
    {
        foreach ([$this->load([]), $this->load(['enabled' => false, 'people' => true]), $this->load(['enabled' => true], '')] as $container) {
            foreach ($container->getDefinitions() as $id => $definition) {
                self::assertFalse(str_starts_with((string) $definition->getClass(), 'Nowo\\BeaconBundle\\Usage\\'), $id);
                self::assertFalse(str_starts_with($id, 'nowo.beacon.usage'), $id);
            }
        }
    }

    public function testCountsWithoutPeopleNeedNoKeyAndNoSecurity(): void
    {
        $container = $this->load(['enabled' => true, 'flush_interval' => 60, 'timeout' => 1.5, 'max_routes' => 100, 'process' => 'persistent']);

        self::assertSame(['$maxRoutes' => 100, '$maxTokens' => 0], $container->getDefinition(UsageAggregator::class)->getArguments());
        self::assertSame([], $container->getDefinition(UsageAggregator::class)->getTags(), 'the aggregate is deliberately not reset with the kernel');
        self::assertFalse($container->hasDefinition(UsageKey::class));
        $listener = $container->getDefinition(UsageListener::class);
        self::assertTrue($listener->hasTag('kernel.event_subscriber'));
        self::assertNull($listener->getArgument('$key'));
        self::assertNull($listener->getArgument('$tokenStorage'));
        self::assertNull($listener->getArgument('$personFilter'));

        $exporter = $container->getDefinition(UsageExporter::class);
        self::assertSame(60, $exporter->getArgument('$flushInterval'));
        self::assertSame(1.5, $exporter->getArgument('$timeout'));
        self::assertEquals(new Reference('http_client'), $exporter->getArgument('$httpClient'), 'a client without retries');
        self::assertSame('%kernel.project_dir%|2.0.1', $exporter->getArgument('$deployMarker'));
        self::assertNull($container->getDefinition('nowo.beacon.usage.dsn_source')->getArgument('$resolver'));
        $flush = $container->getDefinition('nowo.beacon.usage.flush_listener');
        self::assertSame(MetricsFlushListener::class, $flush->getClass());
        self::assertEquals(new Reference(UsageExporter::class), $flush->getArgument('$exporter'));
        self::assertSame('persistent', $flush->getArgument('$process'));
    }

    public function testPeopleWireTheKeyTheTokenStorageAndThePort(): void
    {
        $container = new ContainerBuilder();
        $key       = self::env($container, 'BEACON_USAGE_KEY');
        $this->load(['enabled' => true, 'people' => true, 'key' => $key, 'person_filter' => 'app.usage_filter', 'max_people' => 10], self::DSN, $container);

        self::assertSame(10, $container->getDefinition(UsageAggregator::class)->getArgument('$maxTokens'));
        self::assertSame($key, $container->getDefinition(UsageKey::class)->getArgument('$key'));
        $listener = $container->getDefinition(UsageListener::class);
        self::assertEquals(new Reference(UsageKey::class), $listener->getArgument('$key'));
        self::assertEquals(new Reference('security.token_storage', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $listener->getArgument('$tokenStorage'));
        self::assertEquals(new Reference('app.usage_filter'), $listener->getArgument('$personFilter'));

        $none = $this->load(['enabled' => true, 'people' => true]);
        self::assertNull($none->getDefinition(UsageKey::class)->getArgument('$key'), 'no key: allowed, nobody is counted at runtime');
    }

    public function testALiteralKeyIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('never a literal value');
        $this->load(['enabled' => true, 'people' => true, 'key' => 'test-usage-key-not-a-real-secret-000000']);
    }

    public function testANonStringKeyIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->load(['enabled' => true, 'people' => true, 'key' => 12345]);
    }

    public function testTheFrameworkSecretIsRefused(): void
    {
        $container = new ContainerBuilder();
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('must not be the framework secret');
        $this->load(['enabled' => true, 'people' => true, 'key' => self::env($container, 'APP_SECRET')], self::DSN, $container);
    }

    public function testAnInvalidPersonFilterIdIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['usage' => ['person_filter' => '@app.filter']]]);
    }

    public function testBoundsAboveTheContractAreRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        (new Processor())->processConfiguration(new Configuration(), [['usage' => ['max_routes' => 2001]]]);
    }

    public function testAProviderFeedsTheDsnAndTheTransportReplacesARetryingClient(): void
    {
        $container = $this->load(['enabled' => true], self::DSN, null, ['credentials_provider' => 'app.beacon_credentials']);
        self::assertNotNull($container->getDefinition('nowo.beacon.usage.dsn_source')->getArgument('$resolver'));

        $container->setDefinition(MetricsHttpClientPass::TRANSPORT, new Definition('stdClass'));
        (new MetricsHttpClientPass())->process($container);
        self::assertEquals(new Reference(MetricsHttpClientPass::TRANSPORT), $container->getDefinition(UsageExporter::class)->getArgument('$httpClient'));
    }

    public function testTheUntrackedTokenStorageIsPreferredSoTheSessionIsNotMarkedUsed(): void
    {
        $pass = new UsageTokenStoragePass();
        $pass->process(new ContainerBuilder());

        $counts = $this->load(['enabled' => true]);
        $counts->setDefinition(UsageTokenStoragePass::UNTRACKED, new Definition('stdClass'));
        $pass->process($counts);
        self::assertNull($counts->getDefinition(UsageListener::class)->getArgument('$tokenStorage'), 'without people no storage is read');

        $people = $this->load(['enabled' => true, 'people' => true]);
        $pass->process($people);
        self::assertEquals(new Reference('security.token_storage', ContainerBuilder::NULL_ON_INVALID_REFERENCE), $people->getDefinition(UsageListener::class)->getArgument('$tokenStorage'), 'no SecurityBundle: the plain storage');

        $people->setDefinition(UsageTokenStoragePass::UNTRACKED, new Definition('stdClass'));
        $pass->process($people);
        self::assertEquals(new Reference(UsageTokenStoragePass::UNTRACKED), $people->getDefinition(UsageListener::class)->getArgument('$tokenStorage'));
    }
}
