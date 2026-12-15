<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use LogicException;
use Nowo\BeaconBundle\Dsn\BeaconDsn;

/**
 * Transport without a usable DSN (1.28.0): {@see send()} drops the Envelope and returns false, so the Messenger handler
 * of `transport.mode: messenger` never throws (no endless retries, no failure-transport noise) when BEACON_DSN is empty
 * or malformed in the worker. `nowo_beacon.dsn_policy` decides whether that is reported. Stateless.
 */
final class NullEnvelopeTransport implements EnvelopeTransportInterface
{
    public function send(string $envelopeBody): bool
    {
        return false;
    }

    /**
     * @throws LogicException always: there is no usable DSN
     */
    public function getDsn(): BeaconDsn
    {
        throw new LogicException('No usable Beacon DSN (see nowo:beacon:test).');
    }
}
