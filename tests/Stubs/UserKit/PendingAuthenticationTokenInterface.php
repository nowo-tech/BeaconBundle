<?php

declare(strict_types=1);

namespace Nowo\UserKitBundle\Security;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Test stand-in for UserKit's token of a sign-in still pending a step (only its name matters).
 */
interface PendingAuthenticationTokenInterface extends TokenInterface
{
}
