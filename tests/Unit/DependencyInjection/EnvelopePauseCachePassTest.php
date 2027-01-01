<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\DependencyInjection;

use Nowo\BeaconBundle\DependencyInjection\Compiler\EnvelopePauseCachePass;
use Nowo\BeaconBundle\DependencyInjection\NowoBeaconExtension;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
use Nowo\BeaconBundle\Tests\Fixtures\Cache\ApplicationDbalAdapter;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\AbstractAdapter;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function array_values;
use function str_contains;

/**
 * ZVQ L1 (1.31.1): a compile-time warning when the pause uses a `cache.app` on the database without it being chosen.
 */
#[CoversClass(EnvelopePauseCachePass::class)]
#[CoversClass(NowoBeaconExtension::class)]
final class EnvelopePauseCachePassTest extends TestCase
{
    /**
     * @param callable(ContainerBuilder): void $cacheApp
     *
     * @return list<string>
     */
    private static function warnings(callable $cacheApp, bool $tagged = true): array
    {
        $container = new ContainerBuilder();
        $container->setParameter('app.pdo_class', PdoAdapter::class);
        $container->register('cache.adapter.doctrine_dbal', DoctrineDbalAdapter::class)->setAbstract(true);
        $container->register('cache.adapter.pdo', PdoAdapter::class)->setAbstract(true);
        $container->register('cache.adapter.redis', RedisAdapter::class)->setAbstract(true);
        $cacheApp($container);
        $pause = $container->register(EnvelopePause::class, EnvelopePause::class);
        if ($tagged) {
            $pause->addTag(EnvelopePauseCachePass::TAG);
        }

        (new EnvelopePauseCachePass())->process($container);
        self::assertFalse($pause->hasTag(EnvelopePauseCachePass::TAG), 'the tag is removed');

        return array_values($container->getCompiler()->getLog());
    }

    /**
     * @return iterable<string, array{callable(ContainerBuilder): void, bool}>
     */
    public static function pools(): iterable
    {
        yield 'framework: cache.adapter.doctrine_dbal' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('cache.adapter.doctrine_dbal'));
        }, true];
        yield 'framework: cache.adapter.pdo' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('cache.adapter.pdo'));
        }, true];
        yield 'alias to a child of a child' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('app.db_pool', new ChildDefinition('cache.adapter.doctrine_dbal'));
            $c->setDefinition('app.db_pool.child', new ChildDefinition('app.db_pool'));
            $c->setAlias('app.pool', 'app.db_pool.child');
            $c->setAlias('cache.app', 'app.pool');
        }, true];
        yield 'class from a parameter' => [static function (ContainerBuilder $c): void {
            $c->register('cache.app', '%app.pdo_class%');
        }, true];
        yield 'class with a leading backslash' => [static function (ContainerBuilder $c): void {
            $c->register('cache.app', '\\' . PdoAdapter::class);
        }, true];
        yield 'a subclass' => [static function (ContainerBuilder $c): void {
            $c->register('cache.app', ApplicationDbalAdapter::class);
        }, true];
        yield 'child that names its own class' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', (new ChildDefinition('cache.adapter.doctrine_dbal'))->setClass(RedisAdapter::class));
        }, false];
        yield 'redis' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('cache.adapter.redis'));
        }, false];
        yield 'filesystem' => [static function (ContainerBuilder $c): void {
            $c->register('cache.app', FilesystemAdapter::class);
        }, false];
        yield 'no cache.app' => [static function (ContainerBuilder $c): void {
        }, false];
        yield 'alias to nothing' => [static function (ContainerBuilder $c): void {
            $c->setAlias('cache.app', 'app.missing');
        }, false];
        yield 'parent that does not exist' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('app.missing'));
        }, false];
        yield 'factory without a class' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', (new Definition())->setFactory([new Reference('app.factory'), 'create']));
        }, false];
        yield 'PdoTagAwareAdapter (symfony/cache 8.2)' => [static function (ContainerBuilder $c): void {
            $c->register('cache.app', 'Symfony\\Component\\Cache\\Adapter\\PdoTagAwareAdapter');
        }, true];
        foreach (['mysql://app:pw@db/app', 'pgsql:host=db;dbname=app', 'oci:dbname=//db/app', 'sqlsrv:Server=db;Database=app', 'MySQL://db/app'] as $dsn) {
            yield 'provider DSN ' . $dsn => [self::fromProvider(new Definition(AbstractAdapter::class, [$dsn])), true];
        }

        foreach (['redis://cache:6379', 'memcached://cache', 'file:///tmp', 'sqlite:///%kernel.project_dir%/var/cache.db', 'pdo-mysql://db/app', '%env(CACHE_DSN)%', 'mysql://%env(DB_HOST)%/app'] as $dsn) {
            yield 'provider DSN ' . $dsn => [self::fromProvider(new Definition(AbstractAdapter::class, [$dsn])), false];
        }

        yield 'provider: a DBAL connection' => [self::fromProvider(new Definition('Doctrine\\DBAL\\Connection')), true];
        yield 'provider: PDO' => [self::fromProvider(new Definition(PDO::class)), true];
        yield 'provider: Redis' => [self::fromProvider(new Definition('Redis')), false];
        yield 'provider without a class' => [self::fromProvider(new Definition()), false];
        yield 'provider DSN that is no string' => [self::fromProvider(new Definition(AbstractAdapter::class, [['mysql:']])), false];
        yield 'provider that does not exist' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', (new Definition(AdapterInterface::class, [new Reference('app.missing')]))->setFactory([AbstractAdapter::class, 'createAdapter']));
        }, false];
        yield 'provider that is no reference' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', (new Definition(AdapterInterface::class))->setFactory([AbstractAdapter::class, 'createAdapter']));
        }, false];
        yield 'aliases in a cycle' => [static function (ContainerBuilder $c): void {
            $c->setAlias('cache.app', 'app.a');
            $c->setAlias('app.a', 'app.b');
            $c->setAlias('app.b', 'app.a');
        }, false];
        yield 'parents in a cycle' => [static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('app.a'));
            $c->setDefinition('app.a', new ChildDefinition('cache.app'));
        }, false];
    }

    /**
     * `cache.app` as symfony/cache 8.2 builds it from `cache.default_provider`: an adapter chosen by its provider.
     *
     * @return callable(ContainerBuilder): void
     */
    private static function fromProvider(Definition $provider): callable
    {
        return static function (ContainerBuilder $c) use ($provider): void {
            if ($provider->getClass() === AbstractAdapter::class) {
                $provider->setFactory([AbstractAdapter::class, 'createConnection']);
            }

            $c->setParameter('kernel.project_dir', '/app');
            $c->setDefinition('.cache_connection.x', $provider);
            $c->setAlias('cache.default_provider', '.cache_connection.x');
            $c->setDefinition('cache.app', (new Definition(AdapterInterface::class, [new Reference('cache.default_provider'), '', 0]))->setFactory([AbstractAdapter::class, 'createAdapter']));
        };
    }

    /**
     * @param callable(ContainerBuilder): void $cacheApp
     */
    #[DataProvider('pools')]
    public function testWarnsOnlyForAPoolOnTheDatabase(callable $cacheApp, bool $warns): void
    {
        $warnings = self::warnings($cacheApp);

        self::assertCount($warns ? 1 : 0, $warnings);
        if ($warns) {
            self::assertStringContainsString('nowo_beacon.transport.pause.cache', $warnings[0]);
            self::assertStringContainsString('database', $warnings[0]);
        }
    }

    public function testAPoolChosenExplicitlyIsNeverWarnedAbout(): void
    {
        self::assertSame([], self::warnings(static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('cache.adapter.doctrine_dbal'));
        }, false));
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, bool}>
     */
    public static function configurations(): iterable
    {
        $dsn = 'https://pubkey:fixture-secret@beacon.example.test/5';
        yield 'default' => [[['dsn' => $dsn]], true];
        yield 'pause: true' => [[['dsn' => $dsn, 'transport' => ['pause' => true]]], true];
        yield 'pause without cache' => [[['dsn' => $dsn, 'transport' => ['pause' => ['enabled' => true]]]], true];
        yield 'cache.app by name' => [[['dsn' => $dsn], ['transport' => ['pause' => ['cache' => 'cache.app']]]], false];
        yield 'another pool' => [[['dsn' => $dsn, 'transport' => ['pause' => ['cache' => 'cache.redis']]]], false];
    }

    /**
     * @param list<array<string, mixed>> $configs
     */
    #[DataProvider('configurations')]
    public function testTheExtensionTagsThePauseWhenNoPoolIsNamed(array $configs, bool $tagged): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.debug', false);
        $container->setParameter('kernel.project_dir', __DIR__);
        $container->setParameter('kernel.build_dir', __DIR__);
        $container->setParameter('kernel.cache_dir', __DIR__);
        (new NowoBeaconExtension())->load($configs, $container);

        $pause = $container->getDefinition(EnvelopePause::class);
        self::assertSame($tagged, $pause->hasTag(EnvelopePauseCachePass::TAG));
        $metrics = $pause->getArgument('$metrics');
        self::assertInstanceOf(Reference::class, $metrics);
        self::assertSame(MetricAggregator::class, (string) $metrics);
        self::assertSame(ContainerBuilder::NULL_ON_INVALID_REFERENCE, $metrics->getInvalidBehavior());
    }

    public function testTheWarningNamesNoSecret(): void
    {
        $warnings = self::warnings(static function (ContainerBuilder $c): void {
            $c->setDefinition('cache.app', new ChildDefinition('cache.adapter.doctrine_dbal'));
        });

        self::assertFalse(str_contains($warnings[0], 'fixture-secret'));
        $dsn = self::warnings(self::fromProvider(new Definition(AbstractAdapter::class, ['mysql://app:db-password@db/app'])));
        self::assertStringContainsString('"mysql:" DSN: it queries a database on every Envelope.', $dsn[0]);
        self::assertStringNotContainsString('transaction', $dsn[0], 'a DSN adapter has its own connection');
        self::assertStringNotContainsString('db-password', $dsn[0], 'only the scheme of a DSN');
        self::assertStringContainsString(DoctrineDbalAdapter::class . ': each Envelope reads it on the application\'s database connection, inside its transaction.', $warnings[0]);
    }
}
