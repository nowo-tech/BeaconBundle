<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage\Spool;

use Closure;
use Nowo\BeaconBundle\Usage\Spool\UsageSpoolInterface;
use Nowo\BeaconBundle\Usage\UsageBatch;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageWindow;

use function extension_loaded;
use function file_put_contents;
use function function_exists;
use function hash;
use function json_decode;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;

use const FILE_APPEND;
use const JSON_THROW_ON_ERROR;
use const LOCK_EX;
use const SIGKILL;

/**
 * Helpers shared by the spool tests: FPM-like processes are forked children that end with SIGKILL (no shutdown code
 * of the test runner runs in them, and a kill is also how a crash looks to the spool).
 */
trait SpoolTestTrait
{
    private const HOUR = 1797847200;

    private static function canFork(): bool
    {
        return function_exists('pcntl_fork') && extension_loaded('posix');
    }

    /**
     * @param list<Closure(int): void> $children
     */
    private static function fork(array $children): void
    {
        $pids = [];
        foreach ($children as $index => $child) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                $child($index);
                posix_kill(posix_getpid(), SIGKILL);
            }

            $pids[] = $pid;
        }

        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
    }

    /**
     * One request's counts: `$ok` answers of `$route`, each by another person when `$people` is given.
     *
     * @param list<string> $people
     */
    private static function window(string $route, int $ok, array $people = [], int $hour = self::HOUR): UsageWindow
    {
        $tokens = [];
        foreach ($people as $person) {
            $tokens[] = hash('sha256', $person, true);
        }

        return new UsageWindow([$hour => [$route => [$ok, 0, 0, $tokens]]], 0, 0);
    }

    /**
     * @return Closure(UsageWindow): list<UsageBatch>
     */
    private static function encode(): Closure
    {
        $encoder = new UsageBatchEncoder();

        return static fn (UsageWindow $window): array => $encoder->encode($window, 0);
    }

    /**
     * One flush of an FPM-like process: lock, claim, "send" (append the bodies to `$sent`), empty the outbox, unlock.
     */
    private static function flushInto(UsageSpoolInterface $spool, string $sent): void
    {
        if (!$spool->lock()) {
            return;
        }

        try {
            $spool->flushed(1.0);
            foreach ($spool->claim(self::encode()) as $batch) {
                file_put_contents($sent, $batch->body . "\n", FILE_APPEND | LOCK_EX);
            }

            $spool->saveOutbox([]);
        } finally {
            $spool->unlock();
        }
    }

    /**
     * Totals of the sent bodies: [ok per route, distinct tokens, token occurrences, batch ids].
     *
     * @param list<string> $bodies
     *
     * @return array{0: array<string, int>, 1: array<string, true>, 2: int, 3: list<string>, 4: int}
     */
    private static function totals(array $bodies): array
    {
        $ok      = [];
        $tokens  = [];
        $seen    = 0;
        $ids     = [];
        $dropped = 0;
        foreach ($bodies as $body) {
            /** @var array{batch_id: string, hours: list<array{routes: list<array{route: string, ok: int, people?: list<string>}>}>, dropped?: array{requests: int}} $payload */
            $payload = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            $ids[]   = $payload['batch_id'];
            $dropped += $payload['dropped']['requests'] ?? 0;
            foreach ($payload['hours'] as $hour) {
                foreach ($hour['routes'] as $route) {
                    $ok[$route['route']] = ($ok[$route['route']] ?? 0) + $route['ok'];
                    foreach ($route['people'] ?? [] as $token) {
                        $tokens[$token] = true;
                        ++$seen;
                    }
                }
            }
        }

        return [$ok, $tokens, $seen, $ids, $dropped];
    }
}
