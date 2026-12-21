<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageKernel;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * Stands in for a firewall: the token the test put in the request attribute `_test_token` becomes the request's
 * security token (the storage is reset with the kernel, like the real one).
 */
final class TestFirewall implements EventSubscriberInterface
{
    public function __construct(private readonly TokenStorageInterface $storage)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onKernelRequest', 8]];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $token = $event->getRequest()->attributes->get('_test_token');
        if ($event->isMainRequest()) {
            $this->storage->setToken($token instanceof TokenInterface ? $token : null);
        }
    }
}
