<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Client;

use Nowo\BeaconBundle\Client\BeaconClient;
use Nowo\BeaconBundle\Client\Delivery;
use Nowo\BeaconBundle\Command\DeliveryOutput;
use Nowo\BeaconBundle\Command\DeployCommand;
use Nowo\BeaconBundle\Command\MessengerReportCommand;
use Nowo\BeaconBundle\Command\SelfTestCommand;
use Nowo\BeaconBundle\Connection\BeaconConnectionTester;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\AsyncEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\EnvelopeBuilder;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Envelope\EnvelopeTransport;
use Nowo\BeaconBundle\Envelope\EnvelopeTransportInterface;
use Nowo\BeaconBundle\Envelope\MessengerEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessageHandler;
use Nowo\BeaconBundle\EventListener\BeaconFatalErrorHandler;
use Nowo\BeaconBundle\SelfTest\BeaconSelfTest;
use Nowo\BeaconBundle\Tests\Fixtures\RecordingBeaconClient;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Stamp\SentStamp;
use Symfony\Component\Messenger\Transport\Receiver\ReceiverInterface;

use function restore_error_handler;
use function set_error_handler;

use const E_ERROR;

/**
 * Commands during a pause and with a server that is down: what they send, what they print, how they exit.
 */
#[CoversClass(BeaconClient::class)]
#[CoversClass(Delivery::class)]
#[CoversClass(DeliveryOutput::class)]
#[CoversClass(AsyncEnvelopeTransport::class)]
#[CoversClass(MessengerEnvelopeTransport::class)]
#[CoversClass(SendBeaconEnvelopeMessage::class)]
#[CoversClass(SelfTestCommand::class)]
#[CoversClass(BeaconSelfTest::class)]
#[CoversClass(BeaconFatalErrorHandler::class)]
final class DeliveryTest extends TestCase
{
    private const DSN = 'https://pubkey:fixture-secret@beacon.example.test/5';

    private int $status = 202;

    private int $requests = 0;

    private EnvelopePause $pause;

    /** @var list<SendBeaconEnvelopeMessage> */
    private array $queued = [];

    protected function setUp(): void
    {
        $this->pause = new EnvelopePause(new ArrayAdapter());
        $this->pause->failed(self::dsn(), 'HTTP 503', atOnce: true);
    }

    private static function dsn(): BeaconDsn
    {
        return (new BeaconDsnParser())->parse(self::DSN);
    }

    private function http(): MockHttpClient
    {
        return new MockHttpClient(function (): MockResponse {
            ++$this->requests;

            return new MockResponse('', ['http_code' => $this->status]);
        });
    }

    private function client(string $mode = 'sync', bool $paused = true): BeaconClient
    {
        $pause = $paused ? $this->pause : null;
        $sync  = new EnvelopeTransport($this->http(), self::dsn(), pause: $pause);

        return new BeaconClient(match ($mode) {
            'async'     => new AsyncEnvelopeTransport($sync),
            'messenger' => new MessengerEnvelopeTransport($this->queue(), self::dsn(), $pause),
            'inline'    => new MessengerEnvelopeTransport(new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
                SendBeaconEnvelopeMessage::class => [new SendBeaconEnvelopeMessageHandler($sync, $pause)],
            ]))]), self::dsn(), $pause),
            default => $sync,
        }, new EnvelopeBuilder('test'), pause: $pause);
    }

    private function queue(): MessageBusInterface
    {
        $bus = $this->createStub(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(function (object $message): Envelope {
            self::assertInstanceOf(SendBeaconEnvelopeMessage::class, $message);
            $this->queued[] = $message;

            return new Envelope($message, [new SentStamp('beacon', 'beacon')]);
        });

        return $bus;
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function modes(): iterable
    {
        foreach (['sync', 'async', 'inline'] as $mode) {
            yield $mode => [$mode, true];
            yield $mode . ', pause off' => [$mode, false];
        }
    }

    #[DataProvider('modes')]
    public function testDeployIsSentDuringAPause(string $mode, bool $paused): void
    {
        $tester = new CommandTester(new DeployCommand($this->client($mode, $paused), '1.0.0'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(1, $this->requests);
        self::assertStringContainsString('Deploy of 1.0.0 sent (event ', $tester->getDisplay());
        self::assertSame(!$paused, $this->pause->drops(self::dsn()), 'an accepted order ends the pause');
    }

    #[DataProvider('modes')]
    public function testDeployNeverSaysSentWhenTheServerIsDown(string $mode, bool $paused): void
    {
        $this->status = 503;
        $tester       = new CommandTester(new DeployCommand($this->client($mode, $paused), '1.0.0'));

        self::assertSame(Command::SUCCESS, $tester->execute([]), 'as in 1.30.1');
        self::assertSame(1, $this->requests);
        self::assertStringContainsString('Deploy of 1.0.0 not sent', $tester->getDisplay());
    }

    public function testAQueuedDeploySaysSoAndPassesThePauseInTheWorker(): void
    {
        $tester = new CommandTester(new DeployCommand($this->client('messenger'), '1.0.0'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('Deploy of 1.0.0 queued', $tester->getDisplay());
        self::assertCount(1, $this->queued);
        self::assertTrue($this->queued[0]->ignorePause);

        $this->client('messenger')->captureMessage('x');
        self::assertFalse($this->queued[1]->ignorePause);
    }

    public function testAQueueSnapshotRespectsThePauseAndSaysThatItWasNotSent(): void
    {
        $receiver = $this->createStub(ReceiverInterface::class);
        $tester   = new CommandTester(new MessengerReportCommand($this->client(), new ServiceLocator(['async' => static fn (): ReceiverInterface => $receiver])));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertSame(0, $this->requests);
        self::assertStringContainsString('Queue snapshot not sent', $tester->getDisplay());
    }

    public function testTheSelfTestIsSentDuringAPauseAndReportsARefusal(): void
    {
        foreach ([202 => 'Self-test sent.', 503 => 'did not accept'] as $status => $text) {
            $this->setUp();
            $this->status = $status;
            foreach ([BeaconSelfTest::KIND_CAPTURED_MESSAGE, BeaconSelfTest::KIND_CAPTURED_EXCEPTION] as $kind) {
                $this->requests = 0;
                $tester         = $this->selfTest($this->client());

                self::assertSame(Command::SUCCESS, $tester->execute(['type' => $kind]));
                self::assertSame(1, $this->requests, $kind);
                self::assertStringContainsString($text, $tester->getDisplay());
            }
        }

        self::assertStringContainsString('not_accepted', $tester->getDisplay());
        self::assertStringNotContainsString('Self-test sent', $tester->getDisplay());
    }

    public function testTheSelfTestInMessengerModeSaysQueued(): void
    {
        $tester = $this->selfTest($this->client('messenger'));

        self::assertSame(Command::SUCCESS, $tester->execute(['type' => BeaconSelfTest::KIND_CAPTURED_MESSAGE]));
        self::assertStringContainsString('envelope_queued', $tester->getDisplay());
        self::assertStringNotContainsString('Self-test sent', $tester->getDisplay());
        self::assertTrue($this->pause->drops(self::dsn()), 'the message passes the pause, which goes on for the others');
    }

    public function testTheKindsThatAListenerReportsEndThePause(): void
    {
        // @phpstan-ignore frankenphp.worker.noSetErrorExceptionHandler
        set_error_handler(static fn (): bool => true);
        try {
            $this->selfTest($this->client())->execute(['type' => BeaconSelfTest::KIND_PHP_WARNING]);
        } finally {
            restore_error_handler();
        }

        self::assertFalse($this->pause->drops(self::dsn()));
    }

    public function testAClientOfTheHostApplicationIsNotConfirmed(): void
    {
        $tester = new CommandTester(new DeployCommand(new RecordingBeaconClient(), '1.0.0'));
        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertStringContainsString('not confirmed', $tester->getDisplay());

        $tester = new CommandTester(new SelfTestCommand(new BeaconSelfTest(new RecordingBeaconClient(), new BeaconDsnParser(), self::DSN)));
        self::assertSame(Command::SUCCESS, $tester->execute(['type' => BeaconSelfTest::KIND_CAPTURED_MESSAGE]));
        self::assertStringContainsString('not_confirmed', $tester->getDisplay());
        self::assertStringNotContainsString('Self-test sent', $tester->getDisplay());
    }

    private function selfTest(BeaconClient $client): CommandTester
    {
        return new CommandTester(new SelfTestCommand(new BeaconSelfTest($client, new BeaconDsnParser(), self::DSN)));
    }

    public function testASuccessfulConnectionTestEndsThePause(): void
    {
        $test = fn (): bool => (new BeaconConnectionTester(new BeaconDsnParser(), $this->http(), true, self::DSN, pause: $this->pause))->test()->isSuccess();

        $this->status = 503;
        self::assertFalse($test());
        self::assertTrue($this->pause->drops(self::dsn()));
        $this->status = 202;
        self::assertTrue($test());
        self::assertFalse($this->pause->drops(self::dsn()));
    }

    /**
     * PHP runs no `finally` on a fatal error: the flags of the interrupted send stay set.
     */
    public function testAFatalErrorDuringASendIsReported(): void
    {
        $this->pause->lift(self::dsn());
        $client = $this->client();
        (new ReflectionProperty(BeaconClient::class, 'sending'))->setValue($client, true);
        (new ReflectionProperty(EnvelopePause::class, 'busy'))->setValue($this->pause, true);
        self::assertNull($client->captureMessage('x'));
        self::assertSame(Delivery::DROPPED, $client->deliver(static fn (BeaconClient $copy): ?string => $copy->captureMessage('x'))->outcome);

        (new BeaconFatalErrorHandler($client))->captureFatalError(['type' => E_ERROR, 'message' => 'Allowed memory size exhausted', 'file' => __FILE__, 'line' => 1]);

        self::assertSame(1, $this->requests);
    }

    public function testCapturesCausedByAnExplicitOrderAreDropped(): void
    {
        $client    = null;
        $nested    = 'not run';
        $transport = $this->createStub(EnvelopeTransportInterface::class);
        $transport->method('getDsn')->willReturn(self::dsn());
        $transport->method('send')->willReturnCallback(static function () use (&$client, &$nested): bool {
            self::assertInstanceOf(BeaconClient::class, $client); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
            $nested = $client->captureMessage('logged by the transport');

            return true;
        });
        $client = new BeaconClient($transport, new EnvelopeBuilder('test'));

        self::assertSame(Delivery::SENT, $client->deliver(static fn (BeaconClient $copy): ?string => $copy->captureMessage('x'), true)->outcome);
        self::assertNull($nested);
    }
}
