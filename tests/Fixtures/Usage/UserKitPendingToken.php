<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\Usage;

use Nowo\UserKitBundle\Security\PendingAuthenticationTokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

require_once __DIR__ . '/../../Stubs/UserKit/PendingAuthenticationTokenInterface.php';

/**
 * A token implementing UserKit's pending-authentication interface, without the pending attribute.
 */
final class UserKitPendingToken extends UsernamePasswordToken implements PendingAuthenticationTokenInterface
{
}
