<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Dsn;

use LogicException;
use Nowo\BeaconBundle\Client\BeaconClientFactory;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\DsnCheck;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyReporter;
use Nowo\BeaconBundle\Envelope\NullEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessageHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function implode;

/**
 * `transport.mode: messenger` (1.28.0): the worker's synchronous transport never throws for an empty or malformed DSN;
 * the handler drops each Envelope (no endless retries, no failure-transport noise) and the policy line is written
 * once per process.
 */
final class DsnPolicyMessengerTest extends TestCase
{
    private const SECRET_PART = 'fixture-secret-messenger';

    /** @var list<string> */
    private array $lines = [];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function matrix(): iterable
    {
        foreach (DsnPolicy::ACTIONS as $action) {
            foreach ([DsnCheck::MISSING, DsnCheck::INVALID] as $state) {
                yield $action . ' ' . $state => [$action, $state];
            }
        }
    }

    #[DataProvider('matrix')]
    public function testHandlerDropsEnvelopesWithoutThrowing(string $action, string $state): void
    {
        $http     = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 200]));
        $reporter = new DsnPolicyReporter(new DsnPolicy($action, $action), function (string $line): void {
            $this->lines[] = $line;
        });
        $factory   = new BeaconClientFactory(new BeaconDsnParser(), $http, dsnPolicy: $reporter);
        $dsn       = $state === DsnCheck::MISSING ? '' : 'https://pubMSG:' . self::SECRET_PART . '@beacon.example.invalid/not-a-project';
        $transport = $factory->createSyncTransport(true, $dsn);

        self::assertInstanceOf(NullEnvelopeTransport::class, $transport);
        $handler = new SendBeaconEnvelopeMessageHandler($transport);
        for ($message = 0; $message < 3; ++$message) {
            $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        }
        // A worker rebuilding the handler (e.g. after a reset) still writes one line per process.
        $factory->createSyncTransport(true, $dsn);

        self::assertSame(0, $http->getRequestsCount());
        self::assertCount($action === DsnPolicy::IGNORE ? 0 : 1, $this->lines);
        if ($action !== DsnPolicy::IGNORE) {
            self::assertStringStartsWith('[nowo_beacon] ' . ($action === DsnPolicy::FAIL ? 'error' : 'warning') . ': Beacon DSN (BEACON_DSN) is ' . $state, $this->lines[0]);
        }
        self::assertStringNotContainsString(self::SECRET_PART, implode("\n", $this->lines));
    }

    public function testNullTransportHasNoDsn(): void
    {
        $transport = new NullEnvelopeTransport();
        self::assertFalse($transport->send("envelope\n"));

        $this->expectException(LogicException::class);
        $transport->getDsn();
    }
}
