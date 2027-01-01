<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Metrics\MetricAggregator;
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
use function is_string;
use function max;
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
 * - Starts after {@see FAILURES_IN_A_ROW} failures in a row in all processes together, none of them older than
 *   {@see MAX_SECONDS}: no connection, HTTP 408, any 5xx, a request without an answer (1.31.1; before, no connection,
 *   502, 503 and 504 started it at once). A single failure, such as one 502 while a server is replaced, pauses
 *   nothing. Only HTTP 429 starts it at once: the server asks for fewer requests. Any 2xx clears the count. While it is
 *   above zero, Envelopes are sent without retries ({@see isCounting()}).
 * - Lasts {@see INITIAL_SECONDS}, doubled at each further pause up to {@see MAX_SECONDS}. A readable `Retry-After`
 *   replaces that length (1 … {@see MAX_SECONDS} seconds) and does not count for the growth. Other answers (3xx, other
 *   4xx) concern the Envelope, the credentials or the URL: they neither start nor end anything.
 * - Half-open end (1.31.1): when the time is over, ONE Envelope of all processes is sent as a probe, without retries
 *   ({@see PROBE}); the others are still dropped. Its 2xx ends the pause and forgets the count and the growth; its
 *   failure starts the next pause at once, twice as long. A probe that reports nothing within {@see PROBE_SECONDS}
 *   (a process that ended) lets the next Envelope probe. The probe is owned through the cache: write a random token,
 *   read it back ({@see claimProbe()}).
 * - A 2xx that arrives during a pause ends it when the pause came from a count or when the send ignored the pause
 *   ({@see ignoring()}); after a 429 it belongs to a request started before and is ignored.
 * - There is no lock. Failures are a list of ids and a 2xx writes the ids it saw to another item, so a failure saved at
 *   the same moment cannot bring them back. Two failures saved at the same moment may count as one: the pause then
 *   starts one failure later.
 * - Two log records per pause: that it began (error), and, on the first 2xx after it, how many Envelopes were dropped
 *   (error, or warning for none). Counts are approximate across processes (no atomic increment in PSR-6). Each dropped
 *   Envelope is also counted exactly, per process, in the metric {@see DROPPED_METRIC} when metrics are on.
 *
 * Nothing about a destination is kept in the service (worker mode): only flags that are set during a call, and until
 * when a slow or failing cache is left alone. Never throws.
 *
 * @internal
 */
final class EnvelopePause
{
    public const CACHE_KEY = 'nowo_beacon_envelope_pause';

    public const INITIAL_SECONDS = 10;

    public const MAX_SECONDS = 300;

    /** The growth and the dropped count of an ended pause are kept this long for the next attempt. */
    public const MEMORY_SECONDS = 3600;

    /** Failures start a pause after this many without a 2xx between them (HTTP 429 at once). */
    public const FAILURES_IN_A_ROW = 3;

    /** A probe that reports no answer within this time (its process ended, a long `async` request) lets another one go. */
    public const PROBE_SECONDS = 30;

    /** Counter of the Envelopes dropped by the pause, in this process (`metrics.enabled`). */
    public const DROPPED_METRIC = 'beacon.envelope.dropped';

    /** {@see admit()}: send as usual. */
    public const SEND = 0;

    /** {@see admit()}: send as the probe of a pause that has run out, without retries. */
    public const PROBE = 1;

    /** {@see admit()}: drop the Envelope. */
    public const DROP = 2;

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
     * @param MetricAggregator|null $metrics counts the dropped Envelopes ({@see DROPPED_METRIC}); null without metrics
     */
    public function __construct(
        private readonly CacheItemPoolInterface|Closure|null $cache,
        private readonly ?LoggerInterface $logger = null,
        ?Closure $now = null,
        private readonly ?MetricAggregator $metrics = null,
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
     * Whether an Envelope for this destination must be dropped now. Counts the dropped one. See {@see admit()}.
     *
     * @phpstan-impure
     */
    public function drops(BeaconDsn $dsn): bool
    {
        return $this->admit($dsn) === self::DROP;
    }

    /**
     * What to do with an Envelope for this destination: {@see SEND}, {@see PROBE} (the one send let through when a
     * pause has run out: no retries) or {@see DROP} (counted). An explicit order ({@see ignoring()}) is always sent.
     *
     * @return self::DROP|self::PROBE|self::SEND
     *
     * @phpstan-impure
     */
    public function admit(BeaconDsn $dsn): int
    {
        if ($this->busy) {
            return self::DROP;
        }

        if ($this->ignored) {
            return self::SEND;
        }

        $admission = self::SEND;
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn, &$admission): ?array {
            $now   = ($this->now)();
            $key   = $this->key($dsn);
            $state = $this->state($cache->getItem($key)->get());
            if ($state === null || ($state['until'] <= $now && $state['ended'])) {
                return null;
            }

            // Set before counting: a counter that cannot be stored does not let the Envelope through.
            $admission = $state['until'] > $now ? self::DROP : $this->claimProbe($cache, $key, $state['until'], $now);
            if ($admission === self::DROP) {
                $item = $cache->getItem($key . '_dropped');
                $this->storeDropped($cache, $item, $state['until'], $this->dropped($item->get(), $state['until']) + 1);
            }

            return null;
        });

        if ($admission === self::DROP) {
            $this->countDropped();
        }

        return $admission;
    }

    /**
     * Whether failures are being counted for this destination: the next Envelopes are then sent without the retries of
     * `transport.retry`, so a server that fails on everything gets few requests before the pause starts. False when the
     * cache cannot tell, and for an explicit order ({@see ignoring()}). The probe of a pause has no retries either; that
     * comes from {@see admit()}.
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
            $this->failed($dsn, 'HTTP ' . $status, $retryAfter(), $status === 429);
        } else {
            $this->answeredOther($dsn);
        }
    }

    /**
     * Reports a failure. It starts a pause at once or after {@see FAILURES_IN_A_ROW}, unless one is on already (another
     * process, or a request started before it). When a pause has run out and no 2xx has ended it yet (half-open), any
     * failure starts the next pause at once: the probe, or a request started before, found the server still failing.
     *
     * @param string $reason an HTTP status or an exception class, nothing else
     * @param bool $atOnce false (default, 1.31.1) to count the failure ({@see FAILURES_IN_A_ROW}); true for HTTP 429 only
     */
    public function failed(BeaconDsn $dsn, string $reason, ?string $retryAfter = null, bool $atOnce = false): void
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
            if (!$atOnce && ($state === null || $state['ended'])) {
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

            $cache->save($item->set(['until' => $now + $seconds, 'growth' => $growth, 'counted' => !$atOnce, 'ended' => false])->expiresAfter($seconds + self::MEMORY_SECONDS));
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
     * Ends the pause of a destination, if any, without a probe: every Envelope is sent again. A pause that follows
     * has the same length: repeated tests against a server that is down do not make it grow.
     */
    public function lift(BeaconDsn $dsn): void
    {
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn): ?array {
            $now   = ($this->now)();
            $key   = $this->key($dsn);
            $item  = $cache->getItem($key);
            $state = $this->state($item->get());
            if ($state === null || $state['ended']) {
                return null;
            }

            $dropped = $cache->getItem($key . '_dropped');
            $this->storeDropped($cache, $dropped, $now, $this->dropped($dropped->get(), $state['until']));
            $cache->save($item->set(['until' => $now, 'growth' => intdiv($state['growth'], 2), 'ended' => true] + $state)->expiresAfter(self::MEMORY_SECONDS));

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

            return $cache->deleteItems([$key, $key . '_dropped', $key . '_probe'])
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
     * `ended`: lifted by an explicit order ({@see lift()}); only the growth is kept, there is no probe.
     *
     * @return array{until: float, growth: int, counted: bool, ended: bool}|null
     */
    private function state(mixed $value): ?array
    {
        if (!is_array($value) || !is_float($value['until'] ?? null) || !is_int($value['growth'] ?? null)) {
            return null;
        }

        return $value['until'] > ($this->now)() + self::MAX_SECONDS + self::CLOCK_TOLERANCE_SECONDS
            ? null
            : ['until' => $value['until'], 'growth' => min(self::MAX_SECONDS, max(0, $value['growth'])), 'counted' => ($value['counted'] ?? false) === true, 'ended' => ($value['ended'] ?? false) === true];
    }

    /**
     * Claims the probe of the pause that ended at `$pause`: {@see PROBE} for the one process that owns it, {@see DROP}
     * for the others.
     *
     * PSR-6 has no "add if absent", so ownership is a write followed by a read: a process that finds no live probe
     * writes a random token and reads the item back; it owns the probe when it reads its own token. Of processes that
     * write before any of them reads back, the last writer wins and the others drop. More than one probe goes out only
     * when a process reads "no probe" before another one's write lands and writes after that one has read back: a few
     * probes at most, one per process that reads within about one cache round trip of the first write (bounded by the
     * {@see SLOW_CACHE_SECONDS} limit: a slower cache is left alone), and the window closes as soon as a token is
     * stored. Each extra probe is one more request, reported like any other; none of them is retried. When the
     * token cannot be read back (a cache that keeps nothing), the Envelope is sent: there is then no pause either.
     *
     * @return self::DROP|self::PROBE
     */
    private function claimProbe(CacheItemPoolInterface $cache, string $key, float $pause, float $now): int
    {
        $item = $cache->getItem($key . '_probe');
        if ($this->probe($item->get(), $pause, $now) !== null) {
            return self::DROP;
        }

        $token = bin2hex(random_bytes(8));
        $cache->save($item->set(['token' => $token, 'pause' => $pause, 'until' => $now + self::PROBE_SECONDS])->expiresAfter(self::PROBE_SECONDS + self::CLOCK_TOLERANCE_SECONDS));
        $owner = $this->probe($cache->getItem($key . '_probe')->get(), $pause, $now);

        return $owner === null || $owner === $token ? self::PROBE : self::DROP;
    }

    /**
     * Token of the live probe of the pause that ended at `$pause`; null for none, another pause or a foreign value. A
     * probe that would last longer than {@see PROBE_SECONDS} (a clock that went back) is none.
     */
    private function probe(mixed $value, float $pause, float $now): ?string
    {
        if (!is_array($value) || !is_string($value['token'] ?? null) || ($value['pause'] ?? null) !== $pause || !is_float($value['until'] ?? null)) {
            return null;
        }

        return $value['until'] > $now && $value['until'] <= $now + self::PROBE_SECONDS + self::CLOCK_TOLERANCE_SECONDS ? $value['token'] : null;
    }

    /**
     * An answer that is neither a 2xx nor a failure (3xx, 4xx but 408 and 429) says nothing about the capacity of the
     * server: during the probe of a pause it lets the next Envelope probe at once.
     */
    private function answeredOther(BeaconDsn $dsn): void
    {
        $this->guarded(function (CacheItemPoolInterface $cache) use ($dsn): ?array {
            $key   = $this->key($dsn);
            $state = $this->state($cache->getItem($key)->get());
            if ($state !== null && !$state['ended'] && $state['until'] <= ($this->now)()) {
                $cache->deleteItem($key . '_probe');
            }

            return null;
        });
    }

    /**
     * One more Envelope dropped by the pause, in the metrics of this process (bounded aggregate, emptied at every
     * export; it throws nothing).
     */
    private function countDropped(): void
    {
        $this->metrics?->counter(self::DROPPED_METRIC, 1.0, [], true, '{envelope}');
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
