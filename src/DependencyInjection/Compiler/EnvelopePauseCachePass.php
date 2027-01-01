<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\DependencyInjection\Compiler;

use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

use function class_exists;
use function is_a;
use function is_array;
use function is_string;
use function ltrim;
use function preg_match;
use function sprintf;

/**
 * Warns at compile time (container log) when the pause of the Envelopes uses `cache.app` without it being chosen
 * (`transport.pause.cache` left out) and `cache.app` is on the database (audit ZVQ L1, 1.31.1). Each Envelope would
 * then query a database (on a DBAL or PDO pool, the application's connection, inside its transaction), and find
 * nothing exactly when the database is what fails. Changes nothing else. Runs before Symfony's cache passes decorate the pools (profiler).
 *
 * On the database means, behind any aliases and parent definitions:
 * - a {@see DoctrineDbalAdapter}, a {@see PdoAdapter} or a `PdoTagAwareAdapter` (symfony/cache 8.2), or a subclass;
 * - an adapter that Symfony builds from a provider (`AbstractAdapter::createAdapter()`, `cache.default_provider` of
 *   symfony/cache 8.2) whose DSN is known at compile time and starts with a server database scheme that Symfony
 *   accepts (`mysql:`, `pgsql:`, `oci:`, `sqlsrv:`; not `sqlite:`, a local file), or whose provider service is a
 *   Doctrine DBAL connection or a `PDO`.
 *
 * A DSN that comes from an environment variable is only known at runtime: it is skipped quietly (docs/CONFIGURATION.md).
 */
final class EnvelopePauseCachePass implements CompilerPassInterface
{
    /** On the pause service when `transport.pause.cache` is not set explicitly. */
    public const TAG = 'nowo_beacon.envelope_pause.default_cache';

    public const POOL = 'cache.app';

    /** Parent definitions and aliases followed at most: a cycle or a very long chain gives up quietly. */
    private const MAX_HOPS = 16;

    /** A string, not `::class`: the class exists since symfony/cache 8.2 only. */
    private const DATABASE_ADAPTERS = [DoctrineDbalAdapter::class, PdoAdapter::class, 'Symfony\Component\Cache\Adapter\PdoTagAwareAdapter'];

    private const DATABASE_CONNECTIONS = ['Doctrine\DBAL\Connection', 'PDO'];

    /**
     * Server database schemes that `AbstractAdapter::createConnection()` accepts (it builds a `PdoAdapter` on its own
     * PDO connection); `sqlite:` is left out: a local file, like the filesystem pool.
     */
    private const DATABASE_DSN = '/^(?:mysql|pgsql|oci|sqlsrv):/i';

    private const ON_THE_CONNECTION = 'each Envelope reads it on the application\'s database connection, inside its transaction';

    private const ON_A_DATABASE = 'it queries a database on every Envelope';

    /**
     * {@inheritdoc}
     */
    public function process(ContainerBuilder $container): void
    {
        $tagged = $container->findTaggedServiceIds(self::TAG);
        foreach ($tagged as $id => $tags) {
            $container->getDefinition($id)->clearTag(self::TAG);
        }

        if ($tagged === []) {
            return;
        }

        $found = $this->onTheDatabase($container, self::POOL);
        if ($found === null) {
            return;
        }

        $container->log($this, sprintf(
            'nowo_beacon: the pause of the Envelopes uses "%s", %s: %s. Name a pool that is not on the database (Redis, or the filesystem on one server) in "nowo_beacon.transport.pause.cache"; setting it, even to "%s", removes this warning.',
            self::POOL,
            $found[0],
            $found[1],
            self::POOL,
        ));
    }

    /**
     * What puts the pool on the database and what that costs, for the warning (class names and a DSN scheme, never a
     * DSN); null when it is not on the database or it cannot be told.
     *
     * @return array{0: string, 1: string}|null
     */
    private function onTheDatabase(ContainerBuilder $container, string $id): ?array
    {
        $definition = $this->definition($container, $id);
        for ($hop = 0; $definition instanceof Definition && $hop < self::MAX_HOPS; ++$hop) {
            $factory = $definition->getFactory();
            if (is_array($factory) && ($factory[1] ?? null) === 'createAdapter') {
                return $this->provider($container, $definition->getArguments()[0] ?? null);
            }

            $class = $this->resolvedClass($container, $definition);
            if ($class !== null) {
                return $this->isA($class, self::DATABASE_ADAPTERS) ? ['a ' . $class, self::ON_THE_CONNECTION] : null;
            }

            $definition = $definition instanceof ChildDefinition ? $this->definition($container, $definition->getParent()) : null;
        }

        return null;
    }

    /**
     * Provider of an adapter that Symfony builds: a connection service, or a connection built from a DSN.
     *
     * @return array{0: string, 1: string}|null
     */
    private function provider(ContainerBuilder $container, mixed $provider): ?array
    {
        $definition = $provider instanceof Reference ? $this->definition($container, (string) $provider) : null;
        if (!$definition instanceof Definition) {
            return null;
        }

        $factory = $definition->getFactory();
        if (is_array($factory) && ($factory[1] ?? null) === 'createConnection') {
            $dsn = $container->getParameterBag()->resolveValue($definition->getArguments()[0] ?? null);
            if (!is_string($dsn)) {
                return null;
            }

            $container->resolveEnvPlaceholders($dsn, null, $usedEnvs);
            if (($usedEnvs ?? []) !== []) {
                // Known at runtime only.
                return null;
            }

            return preg_match(self::DATABASE_DSN, $dsn, $scheme) === 1 ? ['an adapter built from a "' . $scheme[0] . '" DSN', self::ON_A_DATABASE] : null;
        }

        $class = $this->resolvedClass($container, $definition);

        return $class !== null && $this->isA($class, self::DATABASE_CONNECTIONS) ? ['an adapter on a ' . $class . ' connection', self::ON_THE_CONNECTION] : null;
    }

    /**
     * Definition of a service through its aliases; null when there is none.
     */
    private function definition(ContainerBuilder $container, string $id): ?Definition
    {
        for ($hop = 0; $container->hasAlias($id) && $hop < self::MAX_HOPS; ++$hop) {
            $id = (string) $container->getAlias($id);
        }

        return $container->hasDefinition($id) ? $container->getDefinition($id) : null;
    }

    private function resolvedClass(ContainerBuilder $container, Definition $definition): ?string
    {
        $class = $definition->getClass();
        if (!is_string($class) || $class === '') {
            return null;
        }

        $class = $container->getParameterBag()->resolveValue($class);

        return is_string($class) && $class !== '' ? ltrim($class, '\\') : null;
    }

    /**
     * @param list<string> $parents
     */
    private function isA(string $class, array $parents): bool
    {
        foreach ($parents as $parent) {
            if ($class === $parent || (class_exists($class) && is_a($class, $parent, true))) {
                return true;
            }
        }

        return false;
    }
}
