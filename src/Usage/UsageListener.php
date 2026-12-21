<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use Nowo\BeaconBundle\Support\IgnoredRequestPath;
use Nowo\UserKitBundle\Security\PendingAuthenticationTokenInterface;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function is_string;
use function str_starts_with;

/**
 * Counts each main request once, when its final response is known (`kernel.response` of the main request, after the
 * error controller's sub-request has turned an exception into that response): its route name, its outcome and — with
 * `people` on — the token of the person who got a 1xx–3xx answer.
 *
 * A person is the user of an authenticated security token, unless:
 * - there is no token, no user, or a {@see NullToken} (anonymous);
 * - the session is impersonated (`IS_IMPERSONATOR`: a {@see SwitchUserToken}) — neither the impersonator nor the user;
 * - the sign-in waits for its second factor (a token with the `nowo.authentication_pending` attribute, AuthKit /
 *   UserKit, or a scheb/2fa `TwoFactorTokenInterface`);
 * - the host's {@see UsagePersonFilterInterface} answers false (service accounts).
 *
 * The user identifier goes straight into {@see UsageKey::token()}: it is never assigned, stored, logged or put in an
 * exception here. Any error while deciding counts the request without a person and is not logged.
 *
 * Stateless: nothing of a request survives it except the aggregate.
 *
 * @internal
 */
final class UsageListener implements EventSubscriberInterface
{
    public const PENDING_ATTRIBUTE = 'nowo.authentication_pending';

    /** Set by Symfony's ContextListener when the session firewall ran during the request. */
    public const FIREWALL_RUN_ATTRIBUTE = '_security_firewall_run';

    /** UserKit's pending-authentication token interface (a token pending a second step, without the attribute). */
    public const USERKIT_PENDING_TOKEN = 'Nowo\\UserKitBundle\\Security\\PendingAuthenticationTokenInterface';

    /**
     * @param list<string> $ignorePaths path prefixes (`nowo_beacon.ignore_paths`)
     * @param list<string> $ignoreRoutes route-name prefixes (`nowo_beacon.ignore_routes`)
     */
    public function __construct(
        private readonly UsageAggregator $aggregator,
        private readonly ?UsageKey $key = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?UsagePersonFilterInterface $personFilter = null,
        private readonly array $ignorePaths = IgnoredRequestPath::DEFAULTS,
        private readonly array $ignoreRoutes = [],
    ) {
    }

    /**
     * {@inheritdoc}
     */
    public static function getSubscribedEvents(): array
    {
        // Late, so that the status other listeners set is the one counted.
        return [KernelEvents::RESPONSE => ['onKernelResponse', -1050]];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (IgnoredRequestPath::matches($request->getPathInfo(), $this->ignorePaths)) {
            return;
        }

        $route = $request->attributes->get('_route');
        $route = is_string($route) ? $route : '';
        foreach ($this->ignoreRoutes as $prefix) {
            if ($prefix !== '' && $route !== '' && str_starts_with($route, $prefix)) {
                return;
            }
        }

        $status = $event->getResponse()->getStatusCode();
        $this->aggregator->record($route, $status, $status < 400 ? $this->person($request) : null);
    }

    /**
     * Token of the person behind the request, or null.
     *
     * Never starts the firewall (audit ZOP-M1): on a lazy firewall that the page did not need, reading the token here
     * — after the session listener (−1000) saved the session — would run the context listener late, reopen and lock
     * the session, refresh the user and write the session again at the end of the process (undoing a concurrent sign
     * out with a non-locking handler). With a session and no firewall run, nobody is counted on that request.
     */
    private function person(Request $request): ?string
    {
        if (!$this->key instanceof UsageKey || !$this->tokenStorage instanceof TokenStorageInterface || $this->key->problem() !== null) {
            return null;
        }

        if ($request->hasPreviousSession() && !$request->attributes->has(self::FIREWALL_RUN_ATTRIBUTE)) {
            return null;
        }

        try {
            $token = $this->tokenStorage->getToken();
            if (!$token instanceof TokenInterface || !$this->isPersonToken($token)) {
                return null;
            }

            $user = $token->getUser();
            if (!$user instanceof UserInterface || ($this->personFilter instanceof UsagePersonFilterInterface && !$this->personFilter->isPerson($user))) {
                return null;
            }

            return $this->key->token($user->getUserIdentifier());
        } catch (Throwable) {
            return null;
        }
    }

    private function isPersonToken(TokenInterface $token): bool
    {
        if ($token instanceof NullToken || $token instanceof SwitchUserToken || $token instanceof TwoFactorTokenInterface || $token instanceof PendingAuthenticationTokenInterface) {
            return false;
        }

        return !$token->hasAttribute(self::PENDING_ATTRIBUTE) || !(bool) $token->getAttribute(self::PENDING_ATTRIBUTE);
    }
}
