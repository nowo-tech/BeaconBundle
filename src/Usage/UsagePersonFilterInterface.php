<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Port (1.30): whether a signed-in user is a person for the usage counts. Answer false for service accounts, API
 * clients, bots, monitoring users and anything else that is not a person using the application.
 *
 * Set `nowo_beacon.usage.person_filter` to the id of a service implementing it. It is called only for a main request
 * with a successful answer (1xx–3xx), a signed-in user, people counting on and a valid usage key; after it the bundle
 * keeps only the user's token. It must not keep the user, and an exception counts the request without a person (the
 * exception is not logged, so it may not carry the identifier anywhere).
 */
interface UsagePersonFilterInterface
{
    public function isPerson(UserInterface $user): bool;
}
