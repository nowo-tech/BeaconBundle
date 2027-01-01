<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function bin2hex;
use function count;
use function ctype_digit;
use function hash;
use function in_array;
use function intdiv;
use function is_array;
use function is_float;
use function is_int;
use function microtime;
use function min;
use function random_bytes;
use function rawurlencode;
use function strval;
use function substr;
use function trim;

use const ARRAY_FILTER_USE_BOTH;

/**
 * Pause of the Envelope sends to one Beacon destination while it cannot take requests (`transport.pause`, 1.31.0).
 *
 * - Shared between processes through a cache pool (`cache.app` by default), items per destination (origin and project
 *   id, hashed: never a key or a DSN). Without a cache that keeps values there is no pause: every Envelope opens its
 *   request, as before 1.31.
 * - Starts at once when the server cannot take any request: no connection, HTTP 408, 429, 502, 503 or 504. Another 5xx
 *   and a request without an answer may be caused by that one Envelope: they start it after {@see FAILURES_IN_A_ROW} in
 *   a row in all processes together, none of them older than {@see MAX_SECONDS}. Any 2xx clears that count. While it
 *   is above zero, Envelopes are sent without retries ({@see isCounting()}).
 * - Lasts {@see INITIAL_SECONDS}, doubled at each further pause up to {@see MAX_SECONDS}. A readable `Retry-After`
 *   replaces that length (1 … {@see MAX_SECONDS} seconds) and does not count for the growth. Other answers (3xx, other
 *   4xx) concern the Envelope, the credentials or the URL: they neither start nor end anything.
 * - Ends by time. The first 2xx after it forgets the growth. A 2xx that arrives during a pause ends it when the pause
 *   came from a count or when the send ignored the pause ({@see ignoring()}); after a refused connection or a 503 it
 *   belongs to a request started before and is ignored.
 * - There is no lock. Failures are a list of ids and a 2xx writes the ids it saw to another item, so a failure saved at
 *   the same moment cannot bring them back. Two failures saved at the same moment may count as one: the pause then
 *   starts one failure later. When a pause ends, a few processes may try at the same time.
 * - Two log records per pause: that it began (error), and, on the first 2xx after it, how many Envelopes were dropped
 *   (error, or warning for none). Counts are approximate across processes (no atomic increment in PSR-6).
 *
 * Nothing about a destination is kept in the service (worker mode): only flags that are set during a call, and until
 * when a slow or failing cache is left alone. Never throws.
 *
 * @internal
 */
final class EnvelopePause
{
    public const CACHE_KEY = 'nowo_beacon_envelope_pause';

    public const INITIAL_SECONDS = 30;

    public const MAX_SECONDS = 300;

    /** The growth and the dropped count of an ended pause are kept this long for the next attempt. */
    public const MEMORY_SECONDS = 3600;

    /** Failures that may be caused by one Envelope start a pause after this many without a 2xx between them. */
    public const FAILURES_IN_A_ROW = 3;

    /** Clocks of two servers may differ by this much. */
    public const CLOCK_TOLERANCE_SECONDS = 60;

    /** A cache that throws, or needs longer than {@see SLOW_CACHE_SECONDS}, is left alone this long by the process. */
    public const CACHE_REST_SECONDS = 30;

    public const SLOW_CACHE_SECONDS = 0.5;

    /** The cache or the logger is being called: an Envelope created now was caused by this class. */
    private bool $busy = false;

    /** The current send ignores the pause ({@see ignoring()}). */
    private bool $ignored = false;

    private float $cacheRestsUntil = 0.0;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param CacheItemPoolInterface|(Closure(): (CacheItemPoolInterface|null))|null $cache a closure breaks the service cycle cache → logger → Monolog handler → client
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     */
    public function __construct(
        private readonly CacheItemPoolInterface|Closure|null $cache,
        private readonly ?LoggerInterface $logger = null,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    /**
     * Whether this class is calling the cache or the logger. An Envelope created meanwhile (a cache failure forwarded by
     * the Monolog or PHP warning handler) must be dropped: sending it would call the cache again, without end.
     */
    public function isBusy(): bool
    {
        return $this->busy;
    }

    /**
     * Whether the current send ignores the pause.
     */
    public function isIgnored(): bool
    {
        return $this->ignored;
    }

    /**
     * Runs a send that is an explicit order of a person or a pipeline: no pause stops it, and a 2xx ends the pause.
     *
     * @template T
     *
     * @param Closure(): T $send
     *
     * @return T
     */
    public function ignoring(Closure $send): mixed
    {
        // @igor-ignore - True only during this call; no request, user or tenant data.
        $this->ignored = true;
        try {
            return $send();
        } finally {
            // @igor-ignore - Cleared when the call ends.
            $this->ignored = false;
        }
    }

    /**
     * After a fatal error, which runs no `finally`: clears the flags of the call that it interrupted.
     */
    public function forgetInterruptedCall(): void
    {
        // @igor-ignore - Clears flags of an interrupted call; the process is ending.
        $this->busy = false;
        // @igor-ignore - Clears flags of an interrupted call; the process is ending.
        $this->ignored = false;
    }

    /**
     * Whether an Envelope for this destination must be dropped now. Counts the dropped one.
     */
    public function drops(BeaconDsn $dsn): bool
    {
        if ($this->busy) {
            return true;
        }

        if ($this->ignored) {
            return false;
        }

        $paused = false;
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn, &$paused): ?array {
            $key   = $this->key($dsn);
            $state = $this->state($cache->getItem($key)->get());
            if ($state === null || $state['until'] <= ($this->now)()) {
                return null;
            }

            // Set before counting: a counter that cannot be stored does not let the Envelope through.
            $paused = true;
            $item   = $cache->getItem($key . '_dropped');
            $this->storeDropped($cache, $item, $state['until'], $this->dropped($item->get(), $state['until']) + 1);

            return null;
        });

        return $paused;
    }

    /**
     * Whether failures are being counted for this destination: the next Envelopes are then sent without the retries of
     * `transport.retry`, so a server that fails on everything gets few requests before the pause starts. False when the
     * cache cannot tell, and for an explicit order ({@see ignoring()}).
     */
    public function isCounting(BeaconDsn $dsn): bool
    {
        $counting = false;
        if (!$this->ignored) {
            $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn, &$counting): ?array {
                $key      = $this->key($dsn);
                $stored   = $this->failures($cache->getItem($key . '_failures')->get());
                $counting = $this->open($cache, $key, $stored, ($this->now)()) !== [];

                return null;
            });
        }

        return $counting;
    }

    /**
     * Reports the HTTP status of a finished request.
     *
     * @param Closure(): ?string $retryAfter reads the `Retry-After` header; only called for a status that may pause
     */
    public function answered(BeaconDsn $dsn, int $status, Closure $retryAfter): void
    {
        if ($status >= 200 && $status < 300) {
            $this->accepted($dsn);
        } elseif ($status === 408 || $status === 429 || $status >= 500) {
            $this->failed($dsn, 'HTTP ' . $status, $retryAfter(), in_array($status, [408, 429, 502, 503, 504], true));
        }
    }

    /**
     * Reports a failure. It starts a pause at once or after {@see FAILURES_IN_A_ROW}, unless one is on already (another
     * process, or a request started before it).
     *
     * @param string $reason an HTTP status or an exception class, nothing else
     * @param bool $atOnce false when the Envelope itself may be the cause
     */
    public function failed(BeaconDsn $dsn, string $reason, ?string $retryAfter = null, bool $atOnce = true): void
    {
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn, $reason, $retryAfter, $atOnce): ?array {
            $now   = ($this->now)();
            $key   = $this->key($dsn);
            $item  = $cache->getItem($key);
            $state = $this->state($item->get());
            if ($state !== null && $state['until'] > $now) {
                return null;
            }

            $list     = $cache->getItem($key . '_failures');
            $stored   = $this->failures($list->get());
            $failures = $this->open($cache, $key, $stored, $now);
            if (!$atOnce) {
                $failures[bin2hex(random_bytes(6))] = (int) $now;
                if (count($failures) < self::FAILURES_IN_A_ROW) {
                    $cache->save($list->set($failures)->expiresAfter(self::MAX_SECONDS));

                    return null;
                }
            }

            $this->clear($cache, $key, $stored);
            $growth  = $state['growth'] ?? 0;
            $seconds = $this->retryAfter($retryAfter, $now);
            if ($seconds === null) {
                $growth  = $growth > 0 ? min(self::MAX_SECONDS, $growth * 2) : self::INITIAL_SECONDS;
                $seconds = $growth;
            }

            $cache->save($item->set(['until' => $now + $seconds, 'growth' => $growth, 'counted' => !$atOnce])->expiresAfter($seconds + self::MEMORY_SECONDS));
            if (($this->state($cache->getItem($key)->get())['until'] ?? 0.0) <= $now) {
                // The cache keeps nothing (null adapter, failing backend): there is no pause to announce.
                return null;
            }

            return ['error', 'Envelopes to Beacon are paused: they are dropped until the pause ends.', $dsn, [
                'reason'                    => $reason,
                'seconds'                   => $seconds,
                'dropped_in_previous_pause' => $state === null ? 0 : $this->dropped($cache->getItem($key . '_dropped')->get(), $state['until']),
            ]];
        });
    }

    /**
     * Ends the pause of a destination, if any. A failure that follows starts one of the same length: repeated tests
     * against a server that is down do not make it grow.
     */
    public function lift(BeaconDsn $dsn): void
    {
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn): ?array {
            $now   = ($this->now)();
            $key   = $this->key($dsn);
            $item  = $cache->getItem($key);
            $state = $this->state($item->get());
            if ($state === null || $state['until'] <= $now) {
                return null;
            }

            $dropped = $cache->getItem($key . '_dropped');
            $this->storeDropped($cache, $dropped, $now, $this->dropped($dropped->get(), $state['until']));
            $cache->save($item->set(['until' => $now, 'growth' => intdiv($state['growth'], 2)] + $state)->expiresAfter(self::MEMORY_SECONDS));

            return null;
        });
    }

    private function accepted(BeaconDsn $dsn): void
    {
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn): ?array {
            $now    = ($this->now)();
            $key    = $this->key($dsn);
            $stored = $this->failures($cache->getItem($key . '_failures')->get());
            if ($this->open($cache, $key, $stored, $now) !== []) {
                // All of the list, also those cleared before: this replaces the ids of the earlier 2xx.
                $this->clear($cache, $key, $stored);
            }

            $state = $this->state($cache->getItem($key)->get());
            if ($state === null || ($state['until'] > $now && !$state['counted'] && !$this->ignored)) {
                return null;
            }

            $dropped = $this->dropped($cache->getItem($key . '_dropped')->get(), $state['until']);

            return $cache->deleteItems([$key, $key . '_dropped'])
                ? [$dropped > 0 ? 'error' : 'warning', 'Beacon takes requests again: the pause of the Envelopes ended.', $dsn, ['dropped' => $dropped]]
                : null;
        });
    }

    /**
     * Stored failures: time by id.
     *
     * @return array<int|string, int>
     */
    private function failures(mixed $value): array
    {
        return is_array($value) ? array_filter($value, is_int(...)) : [];
    }

    /**
     * Stored failures of the last {@see MAX_SECONDS} that no 2xx has cleared. The ids that a 2xx cleared are read after
     * the list, so a 2xx that saw the same failures counts.
     *
     * @param array<int|string, int> $stored
     *
     * @return array<int|string, int>
     */
    private function open(CacheItemPoolInterface $cache, string $key, array $stored, float $now): array
    {
        if ($stored === []) {
            return [];
        }

        $cleared = $cache->getItem($key . '_cleared')->get();
        $cleared = is_array($cleared) ? $cleared : [];

        return array_filter(
            $stored,
            static fn (int $time, int|string $id): bool => $time > $now - self::MAX_SECONDS && !in_array((string) $id, $cleared, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @param array<int|string, int> $failures
     */
    private function clear(CacheItemPoolInterface $cache, string $key, array $failures): void
    {
        if ($failures !== []) {
            $ids = array_map(strval(...), array_keys($failures));
            $cache->save($cache->getItem($key . '_cleared')->set($ids)->expiresAfter(self::MAX_SECONDS + self::CLOCK_TOLERANCE_SECONDS));
        }
    }

    /**
     * Valid state of a destination. A pause that ends later than the longest one allowed (a clock that went back, a
     * foreign value) is no state, so Envelopes can never be stopped for good.
     *
     * @return array{until: float, growth: int, counted: bool}|null
     */
    private function state(mixed $value): ?array
    {
        if (!is_array($value) || !is_float($value['until'] ?? null) || !is_int($value['growth'] ?? null)) {
            return null;
        }

        return $value['until'] > ($this->now)() + self::MAX_SECONDS + self::CLOCK_TOLERANCE_SECONDS
            ? null
            : ['until' => $value['until'], 'growth' => $value['growth'], 'counted' => ($value['counted'] ?? false) === true];
    }

    /**
     * Stores the Envelopes dropped in the pause that ends at `$until`.
     */
    private function storeDropped(CacheItemPoolInterface $cache, CacheItemInterface $item, float $until, int $dropped): void
    {
        $cache->save($item->set(['until' => $until, 'count' => $dropped])->expiresAfter(self::MAX_SECONDS + self::MEMORY_SECONDS));
    }

    /**
     * Envelopes counted for the pause that ends at `$until` (a counter of another pause is 0).
     */
    private function dropped(mixed $counter, float $until): int
    {
        return is_array($counter) && ($counter['until'] ?? null) === $until && is_int($counter['count'] ?? null) ? $counter['count'] : 0;
    }

    /**
     * Seconds of a `Retry-After` header (seconds or an HTTP date), at most {@see MAX_SECONDS}; null when it is missing,
     * unreadable or not in the future.
     */
    private function retryAfter(?string $value, float $now): ?int
    {
        $value = trim((string) $value);
        if (ctype_digit($value)) {
            $seconds = (int) $value;
        } else {
            $date    = $value === '' ? false : DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));
            $seconds = $date === false ? 0 : $date->getTimestamp() - (int) $now;
        }

        return $seconds > 0 ? min(self::MAX_SECONDS, $seconds) : null;
    }

    /**
     * At most 64 characters with every suffix, the length that PSR-6 guarantees.
     */
    private function key(BeaconDsn $dsn): string
    {
        return self::CACHE_KEY . '_' . substr(hash('sha256', $dsn->getOrigin() . '/' . rawurlencode($dsn->getProjectId())), 0, 24);
    }

    /**
     * Flagged, so that Beacon's own Monolog handler skips the record. A logger that fails is not a failure of the cache.
     *
     * @param 'error'|'warning' $level
     * @param array<string, int|string> $context
     */
    private function log(string $level, string $message, BeaconDsn $dsn, array $context): void
    {
        try {
            $this->logger?->log($level, $message, $context + ['project_id' => $dsn->getProjectId(), EnvelopeTransport::LOG_CONTEXT_FLAG => true]);
        } catch (Throwable) {
            // Reporting never throws.
        }
    }

    /**
     * Runs one step against the cache; a failure of the cache ends the step and nothing else. After a failure or a slow
     * step the cache is left alone for a while: a backend that cannot be reached must not delay every capture. The log
     * record that the step returns is written after the measured time, because a log handler may be slow too.
     *
     * @param Closure(CacheItemPoolInterface): (array{'error'|'warning', string, BeaconDsn, array<string, int|string>}|null) $step
     */
    private function guarded(Closure $step): void
    {
        $start = ($this->now)();
        $rest  = $this->cacheRestsUntil - $start;
        if ($this->busy || ($rest > 0 && $rest <= self::CACHE_REST_SECONDS)) {
            return;
        }

        // @igor-ignore - Re-entrancy flag, true only during this call; no request, user or tenant data.
        $this->busy = true;
        try {
            $failed = false;
            $record = null;
            try {
                $cache  = $this->cache instanceof Closure ? ($this->cache)() : $this->cache;
                $record = $cache instanceof CacheItemPoolInterface ? $step($cache) : null;
            } catch (Throwable) {
                // Without a working cache Envelopes are sent as if there were no pause.
                $failed = true;
            }

            $end = ($this->now)();
            if ($failed || $end - $start > self::SLOW_CACHE_SECONDS) {
                // @igor-ignore - Health of the cache backend as this process sees it, one time value; no request, user or tenant data.
                $this->cacheRestsUntil = $end + self::CACHE_REST_SECONDS;
            }

            if ($record !== null) {
                $this->log(...$record);
            }
        } finally {
            // @igor-ignore - Re-entrancy flag, cleared when the call ends.
            $this->busy = false;
        }
    }
}
