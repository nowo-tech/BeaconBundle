<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Command;

use Nowo\BeaconBundle\Client\Delivery;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Says what became of the Envelope of a command. A server that does not take it is a warning with exit code 0, so a
 * deploy does not fail because Beacon is down; an Envelope that was never handed over is an error.
 *
 * @internal
 */
final class DeliveryOutput
{
    public static function report(SymfonyStyle $io, string $what, Delivery $delivery): int
    {
        if ($delivery->outcome === Delivery::DROPPED) {
            $io->error($what . ' not sent: the Envelope could not be built or handed over (see the application log).');

            return Command::FAILURE;
        }

        $event = ' (event ' . $delivery->eventId . ').';
        match ($delivery->outcome) {
            Delivery::SENT          => $io->success($what . ' sent' . $event),
            Delivery::QUEUED        => $io->success($what . ' queued: a Messenger worker sends it' . $event),
            Delivery::NOT_CONFIRMED => $io->note($what . ' handed over, not confirmed: the Beacon client of the application does not report the answer' . $event),
            default                 => $io->warning($what . ' not sent: Beacon did not accept it or cannot be reached now (see the application log).'),
        };

        return Command::SUCCESS;
    }
}
