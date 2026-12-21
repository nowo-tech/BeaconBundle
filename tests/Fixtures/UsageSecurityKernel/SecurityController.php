<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageSecurityKernel;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/public` never reads the user; `/private` does (and needs ROLE_USER).
 */
final class SecurityController
{
    public function __construct(private readonly Security $security)
    {
    }

    public function public(): Response
    {
        return new Response('public');
    }

    public function private(): Response
    {
        return new Response('hello ' . ($this->security->getUser()?->getUserIdentifier() ?? 'nobody'));
    }
}
