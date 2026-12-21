<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\DependencyInjection\Compiler;

use Nowo\BeaconBundle\Usage\UsageListener;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The usage listener reads the token from SecurityBundle's untracked storage when there is one: `security.token_storage`
 * marks the session as used on every read, which would make every counted response `private` (or open a session) just
 * because Beacon looked at who the user is.
 */
final class UsageTokenStoragePass implements CompilerPassInterface
{
    public const UNTRACKED = 'security.untracked_token_storage';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(UsageListener::class) || $container->getDefinition(UsageListener::class)->getArgument('$tokenStorage') === null) {
            return;
        }

        if ($container->hasDefinition(self::UNTRACKED) || $container->hasAlias(self::UNTRACKED)) {
            $container->getDefinition(UsageListener::class)->setArgument('$tokenStorage', new Reference(self::UNTRACKED));
        }
    }
}
