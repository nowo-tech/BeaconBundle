<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage;

use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\Usage\UserKitPendingToken;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageKey;
use Nowo\BeaconBundle\Usage\UsageListener;
use Nowo\BeaconBundle\Usage\UsagePersonFilterInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Scheb\TwoFactorBundle\Security\Authentication\Token\TwoFactorTokenInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;

use function print_r;
use function serialize;
use function str_contains;
use function var_export;

require_once __DIR__ . '/../../Stubs/Scheb/TwoFactorTokenInterface.php';

#[CoversClass(UsageListener::class)]
final class UsageListenerTest extends TestCase
{
    private const KEY = 'test-only-usage-key-0123456789-fake-ABCDEF';

    private const EMAIL = 'alice@example.test';

    private UsageAggregator $aggregator;

    private TokenStorage $tokens;

    protected function setUp(): void
    {
        $this->aggregator = new UsageAggregator();
        $this->tokens     = new TokenStorage();
    }

    /**
     * @param list<string> $ignoreRoutes
     */
    private function listener(?UsagePersonFilterInterface $filter = null, ?UsageKey $key = new UsageKey(self::KEY), array $ignoreRoutes = [], bool $storage = true): UsageListener
    {
        return new UsageListener($this->aggregator, $key, $storage ? $this->tokens : null, $filter, ['/health'], $ignoreRoutes);
    }

    private function respond(UsageListener $listener, ?string $route = 'invoice_show', int $status = 200, int $type = HttpKernelInterface::MAIN_REQUEST, string $path = '/invoices/7', ?Request $request = null): void
    {
        $request ??= Request::create($path);
        if ($route !== null) {
            $request->attributes->set('_route', $route);
        }

        $listener->onKernelResponse(new ResponseEvent($this->createStub(HttpKernelInterface::class), $request, $type, new Response('', $status)));
    }

    private function signIn(?TokenInterface $token = null): void
    {
        $this->tokens->setToken($token ?? new UsernamePasswordToken(new InMemoryUser(self::EMAIL, null, ['ROLE_USER']), 'main', ['ROLE_USER']));
    }

    /**
     * @return array{0: int, 1: int, 2: int, 3: list<string>}
     */
    private function only(string $route = 'invoice_show'): array
    {
        $hours = $this->aggregator->drain()->hours;
        self::assertCount(1, $hours);
        $routes = reset($hours);

        return $routes[$route];
    }

    public function testSubscribesLateToTheResponse(): void
    {
        self::assertSame([KernelEvents::RESPONSE => ['onKernelResponse', -1050]], UsageListener::getSubscribedEvents());
    }

    public function testASignedInPersonIsCountedAsTheirToken(): void
    {
        $this->signIn();
        $this->respond($this->listener());
        $this->respond($this->listener());

        self::assertSame([2, 0, 0, [(new UsageKey(self::KEY))->token(self::EMAIL)]], $this->only());
    }

    public function testWithASessionTheFirewallIsNeverStartedFromHere(): void
    {
        $this->signIn();
        $started = 0;
        $this->tokens->setInitializer(static function () use (&$started): void {
            ++$started;
        });
        $request = Request::create('/invoices/7', cookies: ['MOCKSESSID' => 'abc']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $this->respond($this->listener(), request: $request);
        self::assertSame(0, $started, 'a lazy firewall the page did not need is not run after the response (ZOP-M1)');
        self::assertSame([1, 0, 0, []], $this->only(), 'the request counts, without a person');

        $request = Request::create('/invoices/7', cookies: ['MOCKSESSID' => 'abc']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $request->attributes->set(UsageListener::FIREWALL_RUN_ATTRIBUTE, '_security_main');
        $this->signIn();
        $this->respond($this->listener(), request: $request);
        self::assertSame([1, 0, 0, [(new UsageKey(self::KEY))->token(self::EMAIL)]], $this->only(), 'the firewall already ran: the person counts');
    }

    public function testAUserKitPendingTokenIsNobody(): void
    {
        $this->signIn(new UserKitPendingToken(new InMemoryUser(self::EMAIL, null, ['ROLE_USER']), 'main', ['ROLE_USER']));
        $this->respond($this->listener());

        self::assertSame([1, 0, 0, []], $this->only());
    }

    public function testErrorsCountButNeverAsPeople(): void
    {
        $this->signIn();
        $this->respond($this->listener(), 'invoice_show', 404);
        $this->respond($this->listener(), 'invoice_show', 500);

        self::assertSame([0, 1, 1, []], $this->only());
    }

    public function testSubRequestsAndIgnoredRequestsAreNotCounted(): void
    {
        $this->signIn();
        $listener = $this->listener(null, new UsageKey(self::KEY), ['', 'ingest_']);
        $this->respond($listener, 'invoice_show', 200, HttpKernelInterface::SUB_REQUEST);
        $this->respond($listener, 'health', 200, HttpKernelInterface::MAIN_REQUEST, '/health/live');
        $this->respond($listener, 'ingest_usage');
        self::assertTrue($this->aggregator->isEmpty());

        $this->respond($listener, null, 404, HttpKernelInterface::MAIN_REQUEST, '/nope');
        self::assertSame([0, 1, 0, []], $this->only(UsageAggregator::UNMATCHED), 'an empty prefix ignores nothing; no route is (unmatched)');
    }

    public function testAnonymousRequestsAreNotPeople(): void
    {
        $this->respond($this->listener());
        $this->signIn(new NullToken());
        $this->respond($this->listener());
        $noUser = $this->createStub(TokenInterface::class);
        $noUser->method('getUser')->willReturn(null);
        $this->signIn($noUser);
        $this->respond($this->listener());

        self::assertSame([3, 0, 0, []], $this->only());
    }

    public function testImpersonationIsNeverAPerson(): void
    {
        $original = new UsernamePasswordToken(new InMemoryUser('admin@example.test', null, ['ROLE_ADMIN']), 'main', ['ROLE_ADMIN']);
        $this->signIn(new SwitchUserToken(new InMemoryUser(self::EMAIL, null, ['ROLE_USER']), 'main', ['ROLE_USER'], $original));
        $this->respond($this->listener());

        self::assertSame([1, 0, 0, []], $this->only());
    }

    public function testASignInWaitingForItsSecondFactorIsNotAPerson(): void
    {
        $pending = new UsernamePasswordToken(new InMemoryUser(self::EMAIL, null, ['ROLE_USER']), 'main', ['ROLE_USER']);
        $pending->setAttribute(UsageListener::PENDING_ATTRIBUTE, true);
        $this->signIn($pending);
        $this->respond($this->listener());

        $scheb = $this->createStub(TwoFactorTokenInterface::class);
        $scheb->method('getUser')->willReturn(new InMemoryUser(self::EMAIL, null));
        $this->signIn($scheb);
        $this->respond($this->listener());
        self::assertSame([2, 0, 0, []], $this->only());

        $done = new UsernamePasswordToken(new InMemoryUser(self::EMAIL, null, ['ROLE_USER']), 'main', ['ROLE_USER']);
        $done->setAttribute(UsageListener::PENDING_ATTRIBUTE, false);
        $this->signIn($done);
        $this->respond($this->listener());
        self::assertCount(1, $this->only()[3], 'a completed sign-in is a person');
    }

    public function testTheHostPortDecidesWhoIsAPerson(): void
    {
        $filter = new class implements UsagePersonFilterInterface {
            public function isPerson(UserInterface $user): bool
            {
                if ($user->getUserIdentifier() === 'broken@example.test') {
                    throw new RuntimeException('cannot decide for ' . $user->getUserIdentifier());
                }

                return $user->getUserIdentifier() !== 'robot@example.test';
            }
        };

        $this->signIn(new UsernamePasswordToken(new InMemoryUser('robot@example.test', null, ['ROLE_API']), 'api', ['ROLE_API']));
        $this->respond($this->listener($filter));
        $this->signIn(new UsernamePasswordToken(new InMemoryUser('broken@example.test', null, ['ROLE_USER']), 'main', ['ROLE_USER']));
        $this->respond($this->listener($filter));
        $this->signIn();
        $this->respond($this->listener($filter));

        self::assertSame([3, 0, 0, [(new UsageKey(self::KEY))->token(self::EMAIL)]], $this->only());
    }

    public function testWithoutAValidKeyNobodyIsCountedAndTheFilterIsNotAsked(): void
    {
        $filter = new class implements UsagePersonFilterInterface {
            public int $calls = 0;

            public function isPerson(UserInterface $user): bool
            {
                ++$this->calls;

                return true;
            }
        };

        $logger = new ArrayLogger();
        $this->signIn();
        $this->respond($this->listener($filter, new UsageKey('short', null, $logger)));
        $this->respond($this->listener($filter, null));
        $this->respond($this->listener($filter, new UsageKey(self::KEY), [], false));

        self::assertSame([3, 0, 0, []], $this->only());
        self::assertSame(0, $filter->calls);
        self::assertSame([UsageKey::TOO_SHORT], array_column(array_column($logger->records, 'context'), 'reason'));
    }

    public function testTheListenerHoldsNoRequestState(): void
    {
        foreach ((new ReflectionClass(UsageListener::class))->getProperties() as $property) {
            self::assertTrue($property->isReadOnly(), $property->getName() . ' must be readonly: nothing of a request may survive it');
        }
    }

    public function testTheIdentifierIsKeptNowhere(): void
    {
        $this->signIn();
        $listener = $this->listener();
        $this->respond($listener);

        self::assertFalse(str_contains(serialize($this->aggregator->drain()), self::EMAIL));
        $this->respond($listener);
        self::assertFalse(str_contains(print_r($this->aggregator, true), self::EMAIL));
        self::assertFalse(str_contains(var_export($this->aggregator, true), self::EMAIL), 'the raw state holds HMACs only');
    }
}
