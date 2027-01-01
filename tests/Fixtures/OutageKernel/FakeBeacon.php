<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\OutageKernel;

use Closure;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * The Beacon server and the machine name seen by every {@see OutageKernel} of the PHP process (static on purpose: two
 * kernels stand for two processes that talk to one server).
 */
final class FakeBeacon
{
    /** HTTP status of the answers; 0 = nobody listens. */
    public static int $status = 202; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

    /** @var list<string> */
    public static array $headers = []; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

    /** @var list<array{url: string, body: string}> */
    public static array $requests = []; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

    public static string $hostName = 'test-host'; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

    public static int $compilations = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

    public static function reset(): void
    {
        self::$status       = 202; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::$headers      = []; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::$requests     = []; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::$hostName     = 'test-host'; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
        self::$compilations = 0; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)
    }

    public static function client(): MockHttpClient
    {
        return new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::$requests[] = ['url' => $url, 'body' => (string) $options['body']]; // @phpstan-ignore frankenphp.worker.noMutableStaticProperty (test double state, reset between tests)

            return self::$status === 0
                ? new MockResponse('', ['error' => 'connection refused'])
                : new MockResponse('', ['http_code' => self::$status, 'response_headers' => self::$headers]);
        });
    }

    /**
     * @return Closure(): string
     */
    public static function hostNameSource(): Closure
    {
        return static fn (): string => self::$hostName;
    }
}
