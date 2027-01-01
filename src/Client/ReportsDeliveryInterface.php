<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Client;

use Closure;

/**
 * What the commands of the bundle need from its own clients: the real outcome of a send, and a way past the pause.
 *
 * @internal a client of the host application does not implement it: the commands then say "not confirmed"
 */
interface ReportsDeliveryInterface
{
    /**
     * Runs one capture and reports what became of its Envelope. An `async` transport waits for the answer here.
     *
     * @param Closure(BeaconClient): ?string $capture calls one capture method of the client it receives
     * @param bool $ignorePause an explicit order of a person or a pipeline: `transport.pause` does not stop it
     */
    public function deliver(Closure $capture, bool $ignorePause = false): Delivery;

    /**
     * Ends the pause of the current destination, for failures that a listener or a worker reports later.
     */
    public function liftPause(): void;

    /**
     * Forgets a send that a fatal error interrupted (PHP runs no `finally` then), so that the error can be reported.
     */
    public function forgetInterruptedSend(): void;
}
