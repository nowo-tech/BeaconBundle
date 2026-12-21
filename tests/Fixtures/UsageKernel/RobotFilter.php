<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageKernel;

use Nowo\BeaconBundle\Usage\UsagePersonFilterInterface;
use Symfony\Component\Security\Core\User\UserInterface;

use function str_starts_with;

/**
 * Service accounts are not people.
 */
final class RobotFilter implements UsagePersonFilterInterface
{
    public function isPerson(UserInterface $user): bool
    {
        return !str_starts_with($user->getUserIdentifier(), 'robot@');
    }
}
