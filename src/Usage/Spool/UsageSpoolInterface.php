<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage\Spool;

use Closure;
use Nowo\BeaconBundle\Usage\UsageBatch;
use Nowo\BeaconBundle\Usage\UsageWindow;

/**
 * Shared store of the usage counts of a classic PHP process model (PHP-FPM, CGI), where memory does not survive a
 * request: every process adds its counts, and at most once per interval one process takes them all and sends them.
 *
 * Contract of an implementation:
 * - it holds route names, counts and people tokens — never an identifier — with owner-only access;
 * - it is bounded; what does not fit is counted and comes back in `dropped`;
 * - {@see claim()} is atomic: two processes never take the same counts, and a crash in the middle loses nothing that
 *   was not already sent: the batches it built are kept with their ids until {@see saveOutbox()} removes them, and are
 *   sent again with the same ids (Beacon counts a batch once);
 * - nothing outlives 48 hours (Beacon refuses older hours), and a spool of another usage key is emptied on claim;
 * - no method throws.
 *
 * @internal
 */
interface UsageSpoolInterface
{
    /**
     * Adds the counts of this process.
     */
    public function push(UsageWindow $window): void;

    /**
     * Whether `$interval` seconds have passed since the last flush of any process.
     */
    public function due(float $now, int $interval): bool;

    /**
     * Takes the flush lock without waiting. False: another process is flushing (or the spool cannot be used).
     */
    public function lock(): bool;

    public function unlock(): void;

    /**
     * Under the lock: the batches kept from an earlier flush if there are any, otherwise everything pushed so far,
     * turned into batches by `$encode` and kept (with the claimed counts removed) before they are returned.
     *
     * @param Closure(UsageWindow): list<UsageBatch> $encode
     *
     * @return list<UsageBatch>
     */
    public function claim(Closure $encode): array;

    /**
     * Under the lock: the batches still to send (an empty list removes them).
     *
     * @param list<UsageBatch> $batches
     */
    public function saveOutbox(array $batches): void;

    /**
     * Under the lock: records the time of this flush for {@see due()}.
     */
    public function flushed(float $now): void;
}
