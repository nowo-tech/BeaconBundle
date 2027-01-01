<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\DependencyInjection\Compiler;

use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\DependencyInjection\ChildDefinition;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

use function class_exists;
use function is_a;
use function is_string;
use function ltrim;
use function sprintf;

/**
 * Warns at compile time (container log) when the pause of the Envelopes uses `cache.app` without it being chosen
 * (`transport.pause.cache` left out) and `cache.app` is on the database: a {@see DoctrineDbalAdapter} or a
 * {@see PdoAdapter}, or a subclass, behind any aliases and parent definitions (audit ZVQ L1, 1.31.1). Each Envelope
 * would then query the application's database, inside its transaction, and find nothing exactly when the database is
 * what fails. Changes nothing else. Runs before Symfony's cache passes decorate the pools (profiler).
 */
final class EnvelopePauseCachePass implements CompilerPassInterface
{
    /** On the pause service when `transport.pause.cache` is not set explicitly. */
    public const TAG = 'nowo_beacon.envelope_pause.default_cache';

    public const POOL = 'cache.app';

    /** Parent definitions and aliases followed at most: a cycle or a very long chain gives up quietly. */
    private const MAX_HOPS = 16;

    private const DATABASE_ADAPTERS = [DoctrineDbalAdapter::class, PdoAdapter::class];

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

        $class = $this->classOf($container, self::POOL);
        if ($class === null || !$this->isDatabaseAdapter($class)) {
            return;
        }

        $container->log($this, sprintf(
            'nowo_beacon: the pause of the Envelopes uses "%s", a %s: each Envelope reads it on the application\'s database connection, inside its transaction. Name a pool that is not on the database (Redis, or the filesystem on one server) in "nowo_beacon.transport.pause.cache"; setting it, even to "%s", removes this warning.',
            self::POOL,
            $class,
            self::POOL,
        ));
    }

    /**
     * Class of a service, through aliases and parent definitions; null when it cannot be told.
     */
    private function classOf(ContainerBuilder $container, string $id): ?string
    {
        for ($hop = 0; $hop < self::MAX_HOPS; ++$hop) {
            if ($container->hasAlias($id)) {
                $id = (string) $container->getAlias($id);

                continue;
            }

            if (!$container->hasDefinition($id)) {
                return null;
            }

            $definition = $container->getDefinition($id);
            $class      = $this->resolvedClass($container, $definition);
            if ($class !== null || !$definition instanceof ChildDefinition) {
                return $class;
            }

            $id = $definition->getParent();
        }

        return null;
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

    private function isDatabaseAdapter(string $class): bool
    {
        foreach (self::DATABASE_ADAPTERS as $adapter) {
            if ($class === $adapter || (class_exists($adapter) && class_exists($class) && is_a($class, $adapter, true))) {
                return true;
            }
        }

        return false;
    }
}
