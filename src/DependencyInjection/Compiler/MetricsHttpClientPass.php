<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\DependencyInjection\Compiler;

use Nowo\BeaconBundle\Metrics\MetricsExporter;
use Nowo\BeaconBundle\Usage\UsageExporter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The metrics exporter and the usage exporter (1.30) must not retry (a retrying client holds the worker for seconds against an overloaded Beacon).
 * When the host sets `framework.http_client.retry_failed`, `http_client` is a retrying decorator: use the undecorated
 * `http_client.transport` then, `http_client` otherwise.
 */
final class MetricsHttpClientPass implements CompilerPassInterface
{
    public const TRANSPORT = 'http_client.transport';

    /**
     * {@inheritdoc}
     */
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::TRANSPORT) && !$container->hasAlias(self::TRANSPORT)) {
            return;
        }

        foreach ([MetricsExporter::class, UsageExporter::class] as $id) {
            if ($container->hasDefinition($id)) {
                $container->getDefinition($id)->setArgument('$httpClient', new Reference(self::TRANSPORT));
            }
        }
    }
}
