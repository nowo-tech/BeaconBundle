<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use ArrayObject;
use Nowo\BeaconBundle\Tests\Fixtures\UsageKernel\UsageKernel;
use Nowo\BeaconBundle\Tests\Fixtures\UsageSecurityKernel\CountingUserProvider;
use Nowo\BeaconBundle\Tests\Fixtures\UsageSecurityKernel\UsageSecurityKernel;
use Nowo\BeaconBundle\Usage\UsageListener;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

use function bin2hex;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function glob;
use function is_dir;
use function json_decode;
use function mkdir;
use function random_bytes;
use function session_status;
use function session_write_close;
use function sys_get_temp_dir;

use const JSON_THROW_ON_ERROR;
use const PHP_SESSION_ACTIVE;

/**
 * Real SecurityBundle, lazy firewall, native file sessions (audit ZOP-M1): the usage listener never starts the firewall
 * after the response, so it never reopens, refreshes or writes the session late, and a concurrent sign-out stays.
 */
#[CoversClass(UsageListener::class)]
final class UsageLazyFirewallTest extends TestCase
{
    private const KEY = 'test-only-usage-key-0123456789-fake-ABCDEF';

    private UsageSecurityKernel $kernel;

    private string $dir;

    /** @var array<string, string> */
    private array $cookies = [];

    protected function setUp(): void
    {
        $_SERVER[UsageKernel::KEY_ENV] = self::KEY;
        $this->dir                     = sys_get_temp_dir() . '/nowo-beacon-lazy-firewall-' . bin2hex(random_bytes(6));
        if (!is_dir($this->dir . '/sessions')) {
            mkdir($this->dir . '/sessions', 0700, true);
        }

        $this->kernel = new UsageSecurityKernel($this->dir);
        $this->kernel->boot();
    }

    protected function tearDown(): void
    {
        unset($_SERVER[UsageKernel::KEY_ENV]);
    }

    /**
     * Handles one request; returns the response and whether the session was still open after handle() / terminate().
     *
     * @return array{0: Response, 1: bool, 2: bool, 3: int}
     */
    private function request(string $path): array
    {
        $refreshes   = CountingUserProvider::$refreshes;
        $request     = Request::create($path, 'GET', [], $this->cookies);
        $response    = $this->kernel->handle($request);
        $afterHandle = session_status() === PHP_SESSION_ACTIVE;
        $this->kernel->terminate($request, $response);
        $afterTerminate = session_status() === PHP_SESSION_ACTIVE;
        foreach ($response->headers->getCookies() as $cookie) {
            $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
        }

        return [$response, $afterHandle, $afterTerminate, CountingUserProvider::$refreshes - $refreshes];
    }

    /**
     * Every people token counted so far for a route: in the batches sent and in the spool.
     *
     * @return list<string>
     */
    private function people(string $route): array
    {
        $requests = $this->kernel->getContainer()->get('app.usage_requests');
        self::assertInstanceOf(ArrayObject::class, $requests);
        $tokens = [];
        foreach ($requests as [, $body]) {
            /** @var array{hours: list<array{routes: list<array{route: string, people?: list<string>}>}>} $payload */
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            foreach ($payload['hours'] as $hour) {
                foreach ($hour['routes'] as $entry) {
                    if ($entry['route'] === $route) {
                        $tokens = [...$tokens, ...($entry['people'] ?? [])];
                    }
                }
            }
        }

        foreach (glob($this->dir . '/cache/nowo_beacon_usage/*/spool.log') ?: [] as $file) {
            foreach (explode("\n", (string) file_get_contents($file)) as $line) {
                /** @var array{0: int|string, 1: string, 2?: int, 3?: int, 4?: int, 5?: list<string>}|null $row */
                $row = $line === '' ? null : json_decode($line, true, 4, JSON_THROW_ON_ERROR);
                if ($row !== null && $row[1] === $route) {
                    $tokens = [...$tokens, ...($row[5] ?? [])];
                }
            }
        }

        return $tokens;
    }

    #[RunInSeparateProcess]
    public function testAPageThatNeverReadsTheUserKeepsTheSessionClosedAndASignOutStays(): void
    {
        [$signIn] = $this->request('/public?login=alice@example.test');
        self::assertSame(200, $signIn->getStatusCode());
        if (session_status() === PHP_SESSION_ACTIVE) {
            // @phpstan-ignore frankenphp.worker.noNativeSessionApi (test: what PHP does at the end of a classic process)
            session_write_close();
        }

        self::assertSame(200, $this->request('/private')[0]->getStatusCode(), 'signed in');
        self::assertCount(1, $this->people('private_page'), 'a page that reads the user counts the person');

        // Request A: a page that never reads the user, on the lazy firewall.
        $before                                                        = $this->people('public_page');
        [$response, $openAfterHandle, $openAfterTerminate, $refreshes] = $this->request('/public');
        self::assertSame(200, $response->getStatusCode());
        self::assertFalse($openAfterHandle, 'the session is not reopened after the session listener saved it');
        self::assertFalse($openAfterTerminate, 'not during the export either');
        self::assertSame(0, $refreshes, 'no refreshUser(): the firewall was not started from the usage listener');
        self::assertSame($before, $this->people('public_page'), 'the request counts without a person');

        // Request B, meanwhile: "sign out everywhere" empties the stored session.
        foreach (glob($this->dir . '/sessions/sess_*') ?: [] as $file) {
            file_put_contents($file, '');
        }

        // End of request A's process: PHP would write a still-open session now.
        if (session_status() === PHP_SESSION_ACTIVE) {
            // @phpstan-ignore frankenphp.worker.noNativeSessionApi (test: what PHP does at the end of a classic process)
            session_write_close();
        }

        self::assertSame(401, $this->request('/private')[0]->getStatusCode(), 'the sign-out stays: nothing wrote the old token back');

        self::assertSame([], glob($this->dir . '/cache/nowo_beacon_usage/*/*sess*') ?: [], 'the spool never touches the session');
    }
}
