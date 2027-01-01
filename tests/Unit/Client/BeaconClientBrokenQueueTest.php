<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Client;

use Closure;
use Monolog\Handler\AbstractProcessingHandler;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\LogRecord;
use Nowo\BeaconBundle\Client\BeaconClient;
use Nowo\BeaconBundle\Context\UserContextProviderInterface;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\EnvelopeBuilder;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Envelope\EnvelopeTransport;
use Nowo\BeaconBundle\Envelope\MessengerEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\SendOptions;
use Nowo\BeaconBundle\EventListener\BeaconExceptionListener;
use Nowo\BeaconBundle\EventListener\BeaconPhpWarningHandler;
use Nowo\BeaconBundle\Monolog\BeaconMonologHandler;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

use function json_encode;

use const E_WARNING;

/**
 * `transport.mode: messenger` with a queue that is down: until 1.30.1 its exception reached the caller of `capture*()`
 * and every listener that captures.
 */
#[CoversClass(BeaconClient::class)]
final class BeaconClientBrokenQueueTest extends TestCase
{
    private int $dispatches = 0;

    private static function dsn(): BeaconDsn
    {
        return (new BeaconDsnParser())->parse('https://pubkey:fixture-secret@beacon.example.test/5');
    }

    /**
     * @param (Closure(): void)|null $before runs in dispatch(), before it fails
     */
    private function brokenQueue(?Closure $before = null): MessengerEnvelopeTransport
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function () use ($before): never {
            ++$this->dispatches;
            if ($before instanceof Closure) {
                $before();
            }

            throw new TransportException('Could not connect to db.example.test as queue-user with payload-text');
        });

        return new MessengerEnvelopeTransport($bus, self::dsn());
    }

    private function client(MessengerEnvelopeTransport $transport, LoggerInterface $logger): BeaconClient
    {
        return new BeaconClient($transport, new EnvelopeBuilder('test'), logger: $logger);
    }

    public function testNoCaptureThrowsAndEachDroppedEnvelopeIsLoggedOnceWithoutSecrets(): void
    {
        $logger = new ArrayLogger();
        $client = $this->client($this->brokenQueue(), $logger);

        $results = [
            $client->captureException(new RuntimeException('payload-text')),
            $client->captureMessage('payload-text'),
            $client->captureTransaction('payload-text', 1.0, 2.0),
            $client->captureDeploy(['release' => 'payload-text']),
            $client->captureQueueSnapshot([['name' => 'payload-text', 'count' => 1, 'failure' => false]]),
            $client->captureScheduleCatalog([]),
            $client->captureCheckIn(['run_id' => 'payload-text']),
        ];

        self::assertSame([null, null, null, null, null, null, null], $results);
        self::assertSame(7, $this->dispatches);
        self::assertCount(7, $logger->records);
        self::assertSame(['reason' => TransportException::class, 'nowo_beacon_transport' => true], $logger->records[0]['context']);
        self::assertSame('error', $logger->records[0]['level']);
        $dump = (string) json_encode($logger->records);
        foreach (['fixture-secret', 'pubkey', 'queue-user', 'db.example.test', 'payload-text'] as $needle) {
            self::assertStringNotContainsString($needle, $dump);
        }
    }

    public function testTheExceptionListenerLeavesTheResponseToTheApplication(): void
    {
        $listener = new BeaconExceptionListener($this->client($this->brokenQueue(), new ArrayLogger()), true);
        $event    = new ExceptionEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, new RuntimeException('host error'));

        $listener->onKernelException($event);

        self::assertSame(1, $this->dispatches);
        self::assertSame('host error', $event->getThrowable()->getMessage());
    }

    public function testErrorsLoggedByTheQueueNeverLoopThroughMonolog(): void
    {
        $records = new TestHandler();
        $logger  = new Logger('app', [$records]);
        $client  = $this->client($this->brokenQueue(static function () use ($logger): void {
            $logger->error('The queue is down.');
        }), $logger);
        $logger->pushHandler(new BeaconMonologHandler($client, Level::Warning));

        $logger->error('An error of the application.');

        self::assertSame(1, $this->dispatches, 'neither the log of the queue nor the one of the bundle is captured');
        self::assertCount(3, $records->getRecords(), 'the other handlers get all of them');
        self::assertNull($client->captureMessage('manual'));
        self::assertSame(2, $this->dispatches, 'the guard ends with the send');
    }

    /**
     * A handler of the host application that reports each error record, flagged or not, with the same client.
     */
    private static function hostHandler(Closure $client): AbstractProcessingHandler
    {
        return new class($client) extends AbstractProcessingHandler {
            public function __construct(private readonly Closure $client)
            {
                parent::__construct(Level::Error);
            }

            protected function write(LogRecord $record): void
            {
                ($this->client)()->captureMessage($record->message);
            }
        };
    }

    public function testAHandlerOfTheHostThatCapturesErrorsNeverLoops(): void
    {
        $client = null;
        $logger = new Logger('app', [self::hostHandler(static function () use (&$client): BeaconClient {
            self::assertInstanceOf(BeaconClient::class, $client); // @phpstan-ignore staticMethod.impossibleType (set by a closure)

            return $client;
        })]);
        $client = $this->client($this->brokenQueue(), $logger);

        self::assertNull($client->captureMessage('manual'));
        self::assertSame(1, $this->dispatches);
    }

    public function testRecordsOfThePauseNeverBecomeEnvelopes(): void
    {
        $requests = 0;
        $status   = 429;
        $time     = 1_800_000_000.0;
        $client   = null;
        $get      = static function () use (&$client): BeaconClient {
            self::assertInstanceOf(BeaconClient::class, $client); // @phpstan-ignore staticMethod.impossibleType (set by a closure)

            return $client;
        };
        $written = new TestHandler(Level::Error);
        $logger  = new Logger('app', [$written]);
        $pause   = new EnvelopePause(new ArrayAdapter(), $logger, static function () use (&$time): float {
            return $time;
        });
        $http = new MockHttpClient(static function () use (&$requests, &$status): MockResponse {
            ++$requests;

            return new MockResponse('', ['http_code' => $status]);
        });
        $client = new BeaconClient(new EnvelopeTransport($http, self::dsn(), pause: $pause), new EnvelopeBuilder('test'), pause: $pause);

        // The real handler, at the level of the records; the pause is called directly, so no send guards it.
        $logger->pushHandler(new BeaconMonologHandler($client, Level::Error));
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertTrue($pause->drops(self::dsn()));
        $time += 30;
        $pause->answered(self::dsn(), 202, static fn (): null => null);
        self::assertSame(0, $requests);
        self::assertCount(2, $written->getRecords(), 'both are error records for the other handlers');

        // A handler of the host application does not know the flag.
        $logger->pushHandler(self::hostHandler($get));
        $client->captureMessage('fails and starts the pause');
        self::assertSame(1, $requests); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
        $client->captureMessage('dropped');
        $time += 30;
        $status = 202;
        $client->captureMessage('accepted and ends the pause');
        self::assertSame(2, $requests); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
        self::assertCount(4, $written->getRecords());

        // Outside a capture, as in the flush of the async mode or in a worker.
        $pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
        self::assertSame(2, $requests); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
        self::assertCount(5, $written->getRecords());
    }

    public function testAPhpWarningRaisedByTheQueueNeverLoops(): void
    {
        $handler = null;
        $client  = $this->client($this->brokenQueue(static function () use (&$handler): void {
            self::assertInstanceOf(BeaconPhpWarningHandler::class, $handler); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
            $handler->handle(E_WARNING, 'connect(): Connection refused', __FILE__, 1);
        }), new ArrayLogger());
        $handler = new BeaconPhpWarningHandler($client, true, E_WARNING);

        self::assertNull($client->captureMessage('manual'));
        self::assertSame(1, $this->dispatches);
    }

    public function testAnEnvelopeThatCannotBeBuiltIsDroppedToo(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $user = $this->createStub(UserContextProviderInterface::class);
        $user->method('getUserContext')->willThrowException(new RuntimeException('session store down'));
        $logger  = new ArrayLogger();
        $builder = new EnvelopeBuilder('test', null, 'ci-host', new SendOptions(user: true), $user);

        self::assertNull((new BeaconClient(new MessengerEnvelopeTransport($bus, self::dsn()), $builder, logger: $logger))->captureMessage('x'));
        self::assertCount(1, $logger->records);
    }

    public function testALoggerThatFailsNeverReachesTheCaller(): void
    {
        $logger = new class extends AbstractLogger {
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('log disk full');
            }
        };

        self::assertNull($this->client($this->brokenQueue(), $logger)->captureMessage('x'));
        self::assertNull((new BeaconClient($this->brokenQueue(), new EnvelopeBuilder('test')))->captureMessage('no logger'));
    }

    public function testAWorkingQueueStillReturnsTheEventId(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        self::assertNotNull($this->client(new MessengerEnvelopeTransport($bus, self::dsn()), new ArrayLogger())->captureMessage('x'));
    }
}
