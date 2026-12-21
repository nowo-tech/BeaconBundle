<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Integration;

use ArrayObject;
use DateTimeImmutable;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Tests\Fixtures\Usage\BeaconUsageRules;
use Nowo\BeaconBundle\Tests\Fixtures\UsageKernel\UsageKernel;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageExporter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\Service\ResetInterface;
use Throwable;

use function dirname;
use function file_get_contents;
use function fileperms;
use function get_debug_type;
use function glob;
use function gmdate;
use function hash_hmac;
use function is_scalar;
use function json_decode;
use function str_contains;
use function unlink;
use function var_export;

use const JSON_THROW_ON_ERROR;

/**
 * `nowo_beacon.usage` with `people` in a booted kernel: who is a person, what is counted once, and that no user
 * identifier reaches a request to Beacon, a log record or the process state.
 */
final class UsageIntegrationTest extends TestCase
{
    /** Clearly fake test key. */
    private const KEY = 'test-only-usage-key-0123456789-fake-ABCDEF';

    private const PEOPLE = ['alice@example.test', 'bob@example.test', 'robot@example.test', 'carol@example.test', 'admin@example.test'];

    protected function setUp(): void
    {
        $_SERVER[UsageKernel::KEY_ENV] = self::KEY;
        unset($_SERVER['FRANKENPHP_WORKER']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER[UsageKernel::KEY_ENV]);
    }

    private static function user(string $identifier): TokenInterface
    {
        return new UsernamePasswordToken(new InMemoryUser($identifier, null, ['ROLE_USER']), 'main', ['ROLE_USER']);
    }

    private function request(UsageKernel $kernel, string $path, ?TokenInterface $token): void
    {
        $request = Request::create($path);
        $request->attributes->set('_test_token', $token);
        $response = $kernel->handle($request, HttpKernelInterface::MAIN_REQUEST, true);
        $kernel->terminate($request, $response);
    }

    /**
     * Sums every batch sent: route => [ok, client_error, server_error, tokens].
     *
     * @return array{0: array<string, array{0: int, 1: int, 2: int, 3: array<string, true>}>, 1: list<string>}
     */
    private function sent(UsageKernel $kernel): array
    {
        $requests = $kernel->getContainer()->get('app.usage_requests');
        self::assertInstanceOf(ArrayObject::class, $requests);
        $routes = [];
        $ids    = [];
        foreach ($requests as [$url, $body]) {
            self::assertSame('https://beacon.example.invalid/api/ingest/v1/7/usage', $url);
            BeaconUsageRules::check($body, new DateTimeImmutable());
            foreach (self::PEOPLE as $identifier) {
                self::assertFalse(str_contains($body, $identifier), 'no identifier in a batch');
            }

            /** @var array{batch_id: string, hours: list<array{routes: list<array{route: string, ok: int, client_error: int, server_error: int, people?: list<string>}>}>} $payload */
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            $ids[]   = $payload['batch_id'];
            foreach ($payload['hours'] as $hour) {
                foreach ($hour['routes'] as $route) {
                    $routes[$route['route']] ??= [0, 0, 0, []];
                    $routes[$route['route']][0] += $route['ok'];
                    $routes[$route['route']][1] += $route['client_error'];
                    $routes[$route['route']][2] += $route['server_error'];
                    foreach ($route['people'] ?? [] as $token) {
                        $routes[$route['route']][3][$token] = true;
                    }
                }
            }
        }

        return [$routes, $ids];
    }

    private static function token(string $identifier): string
    {
        // The token key is derived per Beacon project (7) and UTC month (token_period: month, the default).
        return UsageBatchEncoder::token(hash_hmac('sha256', $identifier, hash_hmac('sha256', 'beacon-usage/v1/7/' . gmdate('Y-m'), self::KEY, true), true));
    }

    private function assertNoIdentifierLogged(UsageKernel $kernel): void
    {
        $logger = $kernel->getContainer()->get('logger');
        self::assertInstanceOf(ArrayLogger::class, $logger);
        $logs = '';
        foreach ($logger->records as $record) {
            $logs .= $record['message'] . "\n";
            foreach ($record['context'] as $value) {
                $logs .= (is_scalar($value) ? (string) $value : ($value instanceof Throwable ? $value->getMessage() : get_debug_type($value))) . "\n";
            }
        }

        foreach ([...self::PEOPLE, self::KEY] as $secret) {
            self::assertFalse(str_contains($logs, $secret), 'nothing of a person or the key is logged');
        }
    }

    private function shutdown(UsageKernel $kernel): void
    {
        foreach ([BeaconFatalErrorHandler::class, BeaconPhpWarningHandler::class] as $id) {
            $handler = $kernel->getContainer()->initialized($id) ? $kernel->getContainer()->get($id) : null;
            if ($handler instanceof BeaconFatalErrorHandler || $handler instanceof BeaconPhpWarningHandler) {
                $handler->unregister();
            }
        }

        $kernel->shutdown();
    }

    public function testClassicProcessCountsEachMainRequestOnceAndOnlyPeopleAsTokens(): void
    {
        $kernel = new UsageKernel('classic');
        $kernel->boot();
        $spool = $kernel->getCacheDir() . '/nowo_beacon_usage';
        foreach (glob($spool . '/*/*') ?: [] as $file) {
            unlink($file);
        }

        $original = self::user('admin@example.test');
        $this->request($kernel, '/invoices/7', self::user('alice@example.test'));
        $this->request($kernel, '/invoices/8', self::user('alice@example.test'));
        $this->request($kernel, '/invoices/9', self::user('bob@example.test'));
        $this->request($kernel, '/invoices/1', null);
        $this->request($kernel, '/invoices/2', self::user('robot@example.test'));
        $this->request($kernel, '/invoices/3', new SwitchUserToken(new InMemoryUser('carol@example.test', null, ['ROLE_USER']), 'main', ['ROLE_USER'], $original));
        $this->request($kernel, '/missing', self::user('alice@example.test'));
        $this->request($kernel, '/boom', self::user('alice@example.test'));
        $this->request($kernel, '/forward', self::user('bob@example.test'));
        $this->request($kernel, '/ingest/ping', self::user('alice@example.test'));
        $this->request($kernel, '/health', self::user('alice@example.test'));

        [$routes, $ids] = $this->sent($kernel);
        self::assertCount(1, $ids, 'classic processes send at most once per min_interval: the first request did');
        self::assertSame([1, 0, 0, [self::token('alice@example.test') => true]], $routes['invoice_show']);
        $files = glob($spool . '/k*/spool.log') ?: [];
        self::assertCount(1, $files, 'the other requests wait in the spool, under a name derived from the key');
        self::assertSame(0700, fileperms(dirname($files[0])) & 0777);
        self::assertSame(0600, fileperms($files[0]) & 0777);
        foreach ([...self::PEOPLE, self::KEY] as $secret) {
            self::assertFalse(str_contains((string) file_get_contents($files[0]), $secret), 'the spool holds tokens, never an identifier or the key');
        }

        // min_interval has passed: the next terminate sends everything the host counted, then empties the spool.
        unlink(dirname($files[0]) . '/last');
        $this->request($kernel, '/health', self::user('alice@example.test'));
        [$routes, $ids] = $this->sent($kernel);
        self::assertCount(2, $ids);
        self::assertCount(2, array_unique($ids));
        self::assertSame([], [...(glob($spool . '/k*/spool.log') ?: []), ...(glob($spool . '/k*/claim-*') ?: []), ...(glob($spool . '/k*/outbox.json') ?: [])], 'nothing is kept after the export');
        self::assertSame([6, 0, 0, [self::token('alice@example.test') => true, self::token('bob@example.test') => true]], $routes['invoice_show'], 'anonymous, service account and impersonation count, but not as people; the forward sub-request does not count');
        self::assertSame([0, 1, 0, []], $routes[UsageAggregator::UNMATCHED]);
        self::assertSame([0, 0, 1, []], $routes['boom'], 'the error controller does not count twice; a 500 is never a person');
        self::assertSame([1, 0, 0, [self::token('bob@example.test') => true]], $routes['forward']);
        self::assertArrayNotHasKey('ingest_ping', $routes);
        self::assertArrayNotHasKey('health', $routes);
        $this->assertNoIdentifierLogged($kernel);

        $this->shutdown($kernel);
    }

    public function testWorkerKeepsOnlyTheAggregateBetweenRequestsAndFlushesAtShutdown(): void
    {
        $_SERVER['FRANKENPHP_WORKER'] = '1';
        $kernel                       = new UsageKernel('auto');
        $kernel->boot();
        $container = $kernel->getContainer();

        $this->request($kernel, '/invoices/7', self::user('alice@example.test'));
        $resetter = $container->get('services_resetter');
        self::assertInstanceOf(ResetInterface::class, $resetter);
        $resetter->reset();
        $this->request($kernel, '/invoices/8', self::user('bob@example.test'));
        $resetter->reset();
        $this->request($kernel, '/invoices/9', null);

        $requests = $container->get('app.usage_requests');
        self::assertInstanceOf(ArrayObject::class, $requests);
        self::assertCount(0, $requests, 'a worker sends once per flush_interval, never per request');
        $aggregator = $container->get(UsageAggregator::class);
        self::assertInstanceOf(UsageAggregator::class, $aggregator);
        self::assertSame(['entries' => 1, 'tokens' => 2, 'dropped_requests' => 0, 'dropped_tokens' => 0], $aggregator->__debugInfo(), 'the aggregate survives kernel.reset; nothing else of a request does');
        foreach (self::PEOPLE as $identifier) {
            self::assertFalse(str_contains(var_export($aggregator, true), $identifier));
        }

        $exporter = $container->get(UsageExporter::class);
        self::assertInstanceOf(UsageExporter::class, $exporter);
        $storage = $container->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $storage);
        $resetter->reset();
        self::assertNull($storage->getToken(), 'the person of the last request is gone after kernel.reset');
        $exporter->shutdown();
        [$routes, $ids] = $this->sent($kernel);
        self::assertCount(1, $ids);
        self::assertSame([3, 0, 0, [self::token('alice@example.test') => true, self::token('bob@example.test') => true]], $routes['invoice_show']);
        self::assertTrue($aggregator->isEmpty());
        $this->assertNoIdentifierLogged($kernel);

        unset($_SERVER['FRANKENPHP_WORKER']);
        $this->shutdown($kernel);
    }
}
