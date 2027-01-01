<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Envelope;

use InvalidArgumentException;
use Nowo\BeaconBundle\Client\Delivery;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Envelope\MessengerEnvelopeTransport;
use Nowo\BeaconBundle\Envelope\SendBeaconEnvelopeMessage;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;

use function array_values;

final class MessengerEnvelopeTransportTest extends TestCase
{
    public function testSendDispatchesMessage(): void
    {
        $dsn = (new BeaconDsnParser())->parse('https://pubkey:secret@beacon.example.com/5');
        $bus = $this->createMock(MessageBusInterface::class);
        $bus
            ->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static function (object $message): bool {
                return $message instanceof SendBeaconEnvelopeMessage
                    && $message->envelopeBody === "header\nitem\n";
            }))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $transport = new MessengerEnvelopeTransport($bus, $dsn);
        self::assertTrue($transport->send("header\nitem\n"));
        self::assertSame($dsn, $transport->getDsn());
    }

    public function testConstructorRejectsBusWithoutDispatch(): void
    {
        $dsn = (new BeaconDsnParser())->parse('https://pubkey:secret@beacon.example.com/5');

        $this->expectException(InvalidArgumentException::class);
        new MessengerEnvelopeTransport(new stdClass(), $dsn);
    }

    public function testSendAndReportSaysWhatBecameOfTheEnvelope(): void
    {
        $dsn = (new BeaconDsnParser())->parse('https://pubkey:secret@beacon.example.com/5');

        self::assertSame(Delivery::SENT, (new MessengerEnvelopeTransport(self::bus(new HandledStamp(true, 'handler')), $dsn))->sendAndReport('body'));
        self::assertSame(Delivery::NOT_ACCEPTED, (new MessengerEnvelopeTransport(self::bus(new HandledStamp(false, 'handler')), $dsn))->sendAndReport('body'));
        self::assertSame(Delivery::QUEUED, (new MessengerEnvelopeTransport(self::bus(), $dsn))->sendAndReport('body'));
    }

    private static function bus(StampInterface ...$stamps): MessageBusInterface
    {
        return new class(array_values($stamps)) implements MessageBusInterface {
            /** @param list<StampInterface> $stamps */
            public function __construct(private readonly array $stamps)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return Envelope::wrap($message, $this->stamps);
            }
        };
    }
}
