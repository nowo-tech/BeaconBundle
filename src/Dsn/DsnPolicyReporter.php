<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Dsn;

use Closure;

use function error_log;

/**
 * Writes the `warn` / `fail` message of `nowo_beacon.dsn_policy` (1.28.0) once per process and per problem.
 *
 * - Written with `error_log()` (stderr for the CLI and FrankenPHP, the SAPI error log elsewhere), never through the PSR
 *   logger: Monolog may carry the Beacon handler, whose client is the one being built (a cycle).
 * - The line holds {@see DsnCheck::describe()}: the reason, never the DSN or the key.
 * - Once per process on purpose: the set of reported problems (at most four: DSN / worker key × missing / invalid) is
 *   kept for the life of the service and never reset per request. In a FrankenPHP worker with the kernel kept alive
 *   that is once per worker process; under PHP-FPM (a fresh container per request) it is once per request that builds
 *   the client. It holds no request data, so nothing leaks between requests.
 */
final class DsnPolicyReporter
{
    /** @var array<string, true> problems already written (fixed, small set of keys) */
    private array $reported = [];

    private readonly Closure $writer;

    /**
     * @param (Closure(string): mixed)|null $writer receives each line (default: `error_log()`)
     */
    public function __construct(
        private readonly DsnPolicy $policy = new DsnPolicy(),
        ?Closure $writer = null,
    ) {
        $this->writer = $writer ?? static fn (string $line): bool => error_log($line);
    }

    /**
     * The configured policy.
     */
    public function policy(): DsnPolicy
    {
        return $this->policy;
    }

    /**
     * Write the check once per process when its action is `warn` or `fail`; `ignore` and valid values write nothing.
     */
    public function report(DsnCheck $check): void
    {
        if (!$check->isReported()) {
            return;
        }

        $key = $check->subject . ':' . $check->state;
        if (isset($this->reported[$key])) {
            return;
        }

        // @igor-ignore - Once-per-process flag by design (a fixed set of four keys, no request data).
        $this->reported[$key] = true;
        ($this->writer)('[nowo_beacon] ' . ($check->fails() ? 'error' : 'warning') . ': ' . $check->describe());
    }
}
