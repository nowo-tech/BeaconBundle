<?php

declare(strict_types=1);

namespace Scheb\TwoFactorBundle\Security\Authentication\Token;

use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Test stand-in for scheb/2fa's token of a sign-in in its second step (only its name matters).
 */
interface TwoFactorTokenInterface extends TokenInterface
{
}
