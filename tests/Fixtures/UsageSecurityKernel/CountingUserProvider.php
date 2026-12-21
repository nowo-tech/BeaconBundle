<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageSecurityKernel;

use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * User provider that counts refreshUser() calls (each is a user-provider query in a real app).
 *
 * @implements UserProviderInterface<InMemoryUser>
 */
final class CountingUserProvider implements UserProviderInterface
{
    // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test fixture: counts refreshUser() calls in one test process)
    public static int $refreshes = 0;

    public function refreshUser(UserInterface $user): UserInterface
    {
        // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test fixture, see above)
        ++self::$refreshes;

        return $this->loadUserByIdentifier($user->getUserIdentifier());
    }

    public function supportsClass(string $class): bool
    {
        return $class === InMemoryUser::class;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        return new InMemoryUser($identifier, null, ['ROLE_USER']);
    }
}
