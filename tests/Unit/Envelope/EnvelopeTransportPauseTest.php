<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Envelope;

use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\AsyncEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\EnvelopePause;
use Nowo\BeaconBundle\Envelope\EnvelopeTransport;
use Nowo\BeaconBundle\Envelope\IngestHttpClientFactory;
use Nowo\BeaconBundle\Envelope\MessengerEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessageHandler;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpClient\Exception\InvalidArgumentException as HttpClientInvalidArgumentException;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Worker;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

use function array_push;
use function array_shift;
use function serialize;
use function unserialize;

/**
 * `transport.pause` through the transports: what opens a request and what does not.
 */
#[CoversClass(EnvelopeTransport::class)]
#[CoversClass(MessengerEnvelopeTransport::class)]
#[CoversClass(SendBeaconEnvelopeMessage::class)]
final class EnvelopeTransportPauseTest extends TestCase
{
    private float $time = 1_800_000_000.0;

    private int $requests = 0;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->logger = new ArrayLogger();
    }

    private static function dsn(): BeaconDsn
    {
        return (new BeaconDsnParser())->parse('https://pubkey:fixture-secret@beacon.example.test/5');
    }

    /**
     * @param list<int|MockResponse|Throwable> $answers then 202
     */
    private function transport(array $answers, ?EnvelopePause $pause = null): EnvelopeTransport
    {
        $client = new MockHttpClient(function () use (&$answers): MockResponse {
            ++$this->requests;
            $next = array_shift($answers) ?? 202;
            if ($next instanceof Throwable) {
                throw $next;
            }

            return $next instanceof MockResponse ? $next : new MockResponse('', ['http_code' => $next]);
        });

        return new EnvelopeTransport($client, self::dsn(), logger: $this->logger, pause: $pause ?? $this->pause());
    }

    private function pause(): EnvelopePause
    {
        return new EnvelopePause(new ArrayAdapter(), $this->logger, fn (): float => $this->time);
    }

    public function testADeadServerCostsOneRequestPerPauseAndTheHandlerNeverWaitsOrThrows(): void
    {
        $dead    = static fn (): MockResponse => new MockResponse('', ['error' => 'connection refused']);
        $handler = new SendBeaconEnvelopeMessageHandler($this->transport([$dead(), $dead()]));

        for ($i = 0; $i < 10; ++$i) {
            $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        }

        self::assertSame(1, $this->requests);

        $this->time += 30;
        for ($i = 0; $i < 10; ++$i) {
            $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        }

        self::assertSame(2, $this->requests);

        $this->time += 60;
        for ($i = 0; $i < 3; ++$i) {
            $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        }

        self::assertSame(5, $this->requests, 'recovered');
    }

    /**
     * The documented worst case of one pause (docs/CONFIGURATION.md): 1 + `max_retries` requests for a status in
     * `retry.status_codes`, one for the others. When the Envelope itself may be the cause, three Envelopes, the second and third without retries.
     */
    #[DataProvider('requestsPerPause')]
    public function testRequestsPerPauseWithTheDefaultRetries(int $status, int $expected): void
    {
        $client = new MockHttpClient(function () use ($status): MockResponse {
            ++$this->requests;

            return $status === 0 ? new MockResponse('', ['error' => 'connection refused']) : new MockResponse('', ['http_code' => $status]);
        });
        // The default number of retries and status codes, without the waits.
        $retrying  = IngestHttpClientFactory::create($client, delayMs: 0, jitter: 0.0, boundRetryAfter: true);
        $transport = new EnvelopeTransport($retrying, self::dsn(), pause: $this->pause());

        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($transport->send("envelope\n"));
        }

        self::assertSame($expected, $this->requests);
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function requestsPerPause(): iterable
    {
        yield 'connection failure' => [0, 1];
        yield '500, three Envelopes' => [500, 5];
        yield '503' => [503, 3];
        yield '429' => [429, 1];
        yield '507, three Envelopes, not in status_codes' => [507, 3];
    }

    public function testADroppedEnvelopeIsReportedAsNotAccepted(): void
    {
        $transport = $this->transport([503]);
        self::assertSame(503, $transport->sendDetailed("envelope\n")->getStatusCode());

        $result = $transport->sendDetailed("envelope\n");
        self::assertFalse($result->isAccepted());
        self::assertNull($result->getStatusCode());
        self::assertStringContainsString('paused', (string) $result->getErrorMessage());
        self::assertNull($transport->startRequest("envelope\n"));
        self::assertNull($transport->startProbeAwareRequest("envelope\n"));
        self::assertSame(1, $this->requests);
    }

    public function testRetryAfterOfTheAnswerIsUsed(): void
    {
        $transport = $this->transport([new MockResponse('', ['http_code' => 429, 'response_headers' => ['Retry-After: 100']])]);
        $transport->send("envelope\n");

        $this->time += 99;
        self::assertFalse($transport->send("envelope\n"));
        ++$this->time;
        self::assertTrue($transport->send("envelope\n"));
        self::assertSame(2, $this->requests);
    }

    public function testAsyncStartsThePauseWhenTheAnswersAreRead(): void
    {
        $async = new AsyncEnvelopeTransport($this->transport([503, 503]));
        self::assertTrue($async->send("envelope\n"));
        self::assertTrue($async->send("envelope\n"));
        $async->flush();

        self::assertFalse($async->send("envelope\n"));
        self::assertSame(2, $this->requests, 'those started before the first answer');
        $this->time += 30;
        self::assertTrue($async->send("envelope\n"), 'two failures together count as one');
    }

    public function testAnInvalidClientOptionIsNoServerFailure(): void
    {
        // Symfony's exception for a bad option is a transport exception as well.
        $bad       = static fn (): HttpClientInvalidArgumentException => new HttpClientInvalidArgumentException('bad option');
        $transport = $this->transport([$bad(), $bad(), $bad()]);
        $transport->send("envelope\n");
        $transport->send("envelope\n");

        self::assertFalse($transport->send("envelope\n"));
        self::assertTrue($transport->send("envelope\n"));
        self::assertSame(4, $this->requests);
    }

    public function testACountThatCannotBeReadKeepsTheRetries(): void
    {
        $client = new MockHttpClient(function (): MockResponse {
            ++$this->requests;

            return new MockResponse('', ['http_code' => 500]);
        });
        $retrying = IngestHttpClientFactory::create($client, delayMs: 0, jitter: 0.0, boundRetryAfter: true);
        $pause    = new EnvelopePause(static fn (): never => throw new RuntimeException('cache down'), $this->logger);

        for ($i = 0; $i < 4; ++$i) {
            (new EnvelopeTransport($retrying, self::dsn(), pause: $pause))->send("envelope\n");
        }

        self::assertSame(12, $this->requests, 'as in 1.30.1');
        self::assertSame([], $this->logger->records);
    }

    /**
     * Symfony's retrying client does not ask the strategy when no address was reached (DNS): these attempts never
     * arrive at a server, and one Envelope starts the pause.
     */
    public function testAnUnresolvedHostNameIsRetriedForOneEnvelopeOnly(): void
    {
        $client = new MockHttpClient(function (): MockResponse {
            ++$this->requests;

            return new MockResponse('', ['error' => 'Could not resolve host', 'primary_ip' => '']);
        });
        $retrying  = IngestHttpClientFactory::create($client, delayMs: 0, jitter: 0.0, boundRetryAfter: true);
        $transport = new EnvelopeTransport($retrying, self::dsn(), pause: $this->pause());

        for ($i = 0; $i < 4; ++$i) {
            self::assertFalse($transport->send("envelope\n"));
        }

        self::assertSame(3, $this->requests);
    }

    /**
     * After its retries an Envelope is gone: nothing keeps it or queues it again.
     */
    public function testAnEnvelopeAnsweredWith500IsDroppedInEveryMode(): void
    {
        $sync = $this->transport([500, 202]);
        self::assertFalse($sync->send("first\n"));
        self::assertTrue($sync->send("second\n"));
        self::assertSame(2, $this->requests);

        $this->requests = 0;
        $async          = new AsyncEnvelopeTransport($this->transport([500]));
        $async->send("first\n");
        $async->flush();
        $async->flush();
        self::assertSame(1, $this->requests);

        $this->requests = 0;
        $queue          = new InMemoryTransport();
        $queue->send(new Envelope(new SendBeaconEnvelopeMessage("first\n")));
        $queue->send(new Envelope(new SendBeaconEnvelopeMessage("second\n")));
        $bus = new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            SendBeaconEnvelopeMessage::class => [new SendBeaconEnvelopeMessageHandler($this->transport([500, 202]))],
        ]))]);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new StopWorkerOnMessageLimitListener(2));
        (new Worker(['beacon' => $queue], $bus, $dispatcher))->run();

        self::assertSame(2, $this->requests);
        self::assertCount(2, $queue->getAcknowledged());
        self::assertSame([], $queue->getRejected());
        self::assertCount(2, $queue->getSent(), 'nothing was queued again');
    }

    public function testOneEnvelopeThatTheServerCannotDigestNeverSilencesTheOthers(): void
    {
        $answers = [];
        for ($i = 0; $i < 10; ++$i) {
            array_push($answers, 500, 202);
        }

        $handler = new SendBeaconEnvelopeMessageHandler($this->transport($answers));
        for ($i = 0; $i < 20; ++$i) {
            $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        }

        self::assertSame(20, $this->requests);
    }

    /**
     * @param array<string, float|int> $info
     */
    #[DataProvider('unanswered')]
    public function testASlowAnswerCountsAndAFailedConnectionPausesAtOnce(array $info, int $expected): void
    {
        $answers = [];
        for ($i = 0; $i < 5; ++$i) {
            $answers[] = new MockResponse('', $info + ['error' => 'Operation timed out']);
        }

        $transport = $this->transport($answers);
        for ($i = 0; $i < 5; ++$i) {
            self::assertFalse($transport->send("envelope\n"));
        }

        self::assertSame($expected, $this->requests);
    }

    /**
     * @return iterable<string, array{array<string, float|int>, int}>
     */
    public static function unanswered(): iterable
    {
        yield 'curl, no connection' => [['request_size' => 0, 'connect_time' => 0.0], 1];
        yield 'curl, TLS failed' => [['request_size' => 0, 'connect_time' => 0.01], 1];
        yield 'curl, slow answer' => [['request_size' => 300, 'connect_time' => 0.01], 3];
        yield 'curl, slow answer on an open connection' => [['request_size' => 300, 'connect_time' => 0.0], 3];
        yield 'other client, no connection' => [['connect_time' => 0.0], 1];
        yield 'other client, slow answer' => [['connect_time' => 0.01], 3];
        yield 'nothing known' => [[], 1];
    }

    public function testATimeoutOfAClientThatSaysNothingCounts(): void
    {
        $response = $this->createStub(ResponseInterface::class);
        $response->method('getInfo')->willReturn(null);
        $response->method('getStatusCode')->willThrowException(new TimeoutException('Idle timeout reached.'));
        $transport = $this->transport([]);

        self::assertFalse($transport->finalizeResponse($response));
        self::assertTrue($transport->send("envelope\n"));
    }

    public function testAnExplicitOrderPassesThePauseInEveryMode(): void
    {
        $pause   = $this->pause();
        $inner   = $this->transport([503, 503, 202], $pause);
        $handler = new SendBeaconEnvelopeMessageHandler($inner, $pause);
        $handler(new SendBeaconEnvelopeMessage("envelope\n"));
        self::assertFalse($handler(new SendBeaconEnvelopeMessage("envelope\n")));
        self::assertSame(1, $this->requests);

        self::assertFalse($pause->ignoring(static fn (): bool => (new AsyncEnvelopeTransport($inner))->sendAndWait("envelope\n")));
        self::assertTrue($handler(new SendBeaconEnvelopeMessage("envelope\n", true)));
        self::assertSame(3, $this->requests);
        self::assertTrue($handler(new SendBeaconEnvelopeMessage("envelope\n")), 'its success ended the pause');
    }

    public function testTheQueuedMessageOnlyCarriesTheFlagWhenItIsSet(): void
    {
        self::assertStringNotContainsString('ignorePause', serialize(new SendBeaconEnvelopeMessage('body')));
        // As 1.30.1 wrote it.
        $old = unserialize('O:52:"' . SendBeaconEnvelopeMessage::class . '":1:{s:12:"envelopeBody";s:4:"body";}');
        self::assertInstanceOf(SendBeaconEnvelopeMessage::class, $old);
        self::assertSame(['body', false], [$old->envelopeBody, $old->ignorePause]);
        $new = unserialize(serialize(new SendBeaconEnvelopeMessage('body', true)));
        self::assertInstanceOf(SendBeaconEnvelopeMessage::class, $new);
        self::assertTrue($new->ignorePause);
    }

    public function testTheLegacyFallbackDoesNotPause(): void
    {
        $transport = $this->transport([404, 202]);

        self::assertTrue($transport->send("envelope\n"));
        self::assertTrue($transport->send("envelope\n"));
    }

    public function testAnEnvelopeCausedByTheCacheCallOfThePauseIsNotQueued(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->expects(self::once())->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $queue  = null;
        $nested = null;
        $pause  = new EnvelopePause(static function () use (&$queue, &$nested): null {
            self::assertInstanceOf(MessengerEnvelopeTransport::class, $queue); // @phpstan-ignore staticMethod.impossibleType (set by a closure)
            $nested = $queue->send("cache warning\n");

            return null;
        });
        $queue = new MessengerEnvelopeTransport($bus, self::dsn(), $pause);

        self::assertTrue($queue->send("envelope\n"));
        self::assertTrue($this->transport([], $pause)->send("envelope\n"));
        self::assertFalse($nested);
    }

    public function testARequestThatCannotStartPausesAtOnce(): void
    {
        $pause     = $this->pause();
        $transport = $this->transport([new TransportException('Connection refused.')], $pause);

        self::assertFalse($transport->send("envelope\n"));
        self::assertTrue($pause->drops(self::dsn()), 'no response: nothing left for the server');
        self::assertSame(1, $this->requests);
    }
}
