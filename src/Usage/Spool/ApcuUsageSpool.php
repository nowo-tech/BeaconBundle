<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage\Spool;

use APCUIterator;
use Closure;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatch;
use Nowo\BeaconBundle\Usage\UsageWindow;
use Psr\Log\LoggerInterface;
use Throwable;

use function apcu_add;
use function apcu_cas;
use function apcu_dec;
use function apcu_delete;
use function apcu_enabled;
use function apcu_fetch;
use function apcu_inc;
use function apcu_store;
use function class_exists;
use function function_exists;
use function is_array;
use function is_float;
use function is_int;
use function is_string;
use function ksort;
use function preg_quote;
use function strlen;

use const APC_ITER_KEY;
use const APC_ITER_VALUE;

/**
 * {@see UsageSpoolInterface} in APCu (shared memory of the PHP-FPM pool; never on disk), preferred when it is enabled.
 *
 * Keys `nowo_beacon_usage:<application>:<namespace>:…` (the application hash keeps apps sharing a pool apart), every
 * one with a time to live of 48 hours:
 * - `seg:<n>`: the counts of one process ({@see SpoolLines}); `n` comes from `apcu_inc(seq)`, so writers never share a
 *   key, and `apcu_store` writes a segment whole. `bytes` counts their size: above `$maxBytes` the overflow goes to the
 *   `dropped_requests` / `dropped_tokens` counters (`apcu_inc`), so all of it is reported; a claim moves them into a
 *   segment with a compare-and-swap.
 * - APCu is shared by every script of one PHP-FPM pool: the application prefix keeps applications from mixing by
 *   mistake, not from reading each other. Give an application that does not trust the others its own pool (user), or
 *   use `shared_store: file`.
 * - Claim (under the `lock` key, taken with `apcu_add` and expiring after {@see LOCK_TTL} seconds should the holder
 *   die): every segment is read, the batches are stored in `outbox` together with the segment keys, and only then are
 *   the segments deleted. After a crash, an outbox deletes the segments it names before it is sent again (same batch
 *   ids): nothing is sent twice or lost.
 * - The keys of other namespaces of the same application (another token key or period) are deleted on claim.
 *
 * @internal
 */
final class ApcuUsageSpool implements UsageSpoolInterface
{
    public const PREFIX = 'nowo_beacon_usage:';

    public const TTL = 172800;

    public const LOCK_TTL = 30;

    private readonly string $prefix;

    private bool $locked = false;

    public function __construct(
        private readonly string $namespace,
        private readonly int $maxRoutes = UsageAggregator::MAX_ROUTES,
        private readonly int $maxTokens = UsageAggregator::MAX_TOKENS,
        private readonly int $maxBytes = 8388608,
        private readonly ?LoggerInterface $logger = null,
        private readonly string $application = 'a0000000000000000',
    ) {
        $this->prefix = self::PREFIX . $application . ':' . $namespace . ':';
    }

    /**
     * Whether APCu can be used by this process (loaded, enabled, and `apc.enable_cli` for a command).
     */
    public static function isAvailable(): bool
    {
        return function_exists('apcu_enabled') && apcu_enabled() && class_exists(APCUIterator::class);
    }

    public function push(UsageWindow $window): void
    {
        if ($window->isEmpty()) {
            return;
        }

        try {
            $lines = SpoolLines::encode($window);
            $bytes = apcu_fetch($this->prefix . 'bytes');
            if (is_int($bytes) && $bytes + strlen($lines) > $this->maxBytes) {
                // Full: one counter for every overflow, so all of it is reported (audit ZOQ-L3).
                [$requests, $tokens] = SpoolLines::totals($window);
                apcu_inc($this->prefix . 'dropped_requests', $requests, $ok, self::TTL);
                apcu_inc($this->prefix . 'dropped_tokens', $tokens, $ok, self::TTL);

                return;
            }

            $seq = apcu_inc($this->prefix . 'seq', 1, $ok, self::TTL);
            if (!is_int($seq) || !apcu_store($this->prefix . 'seg:' . $seq, $lines, self::TTL)) {
                $this->failed('APCu refused the counts (full?)');

                return;
            }

            apcu_inc($this->prefix . 'bytes', strlen($lines), $ok, self::TTL);
        } catch (Throwable $exception) {
            $this->failed($exception::class);
        }
    }

    public function due(float $now, int $interval): bool
    {
        $last = apcu_fetch($this->prefix . 'last');

        return !is_float($last) || $now - $last >= $interval;
    }

    public function lock(): bool
    {
        // @igor-ignore - Lock flag of the current flush, cleared by unlock() in the same terminate.
        $this->locked = apcu_add($this->prefix . 'lock', 1, self::LOCK_TTL);

        return $this->locked;
    }

    public function unlock(): void
    {
        if (!$this->locked) {
            return;
        }

        apcu_delete($this->prefix . 'lock');
        // @igor-ignore - Lock flag of the current flush, cleared here.
        $this->locked = false;
    }

    public function claim(Closure $encode): array
    {
        $this->purge();
        $outbox = $this->readOutbox();
        if ($outbox !== null) {
            $this->deleteSegments($outbox['claims']);

            return $outbox['batches'];
        }

        $this->claimDropped();
        $segments = [];
        foreach (new APCUIterator('/^' . preg_quote($this->prefix . 'seg:', '/') . '\d+$/', APC_ITER_KEY | APC_ITER_VALUE) as $key => $entry) {
            if (is_array($entry) && is_string($entry['value'] ?? null)) {
                $segments[$key] = $entry['value'];
            }
        }

        if ($segments === []) {
            return [];
        }

        ksort($segments);
        $aggregator = new UsageAggregator($this->maxRoutes, $this->maxTokens);
        foreach ($segments as $lines) {
            SpoolLines::read($lines, $aggregator);
        }

        $batches = $encode($aggregator->drain());
        $keys    = [];
        foreach ($segments as $key => $lines) {
            $keys[] = $key;
        }

        $this->writeOutbox($batches, $keys);
        $this->deleteSegments($keys);
        if ($batches === []) {
            $this->writeOutbox([], []);
        }

        return $batches;
    }

    public function saveOutbox(array $batches): void
    {
        $this->writeOutbox($batches, []);
    }

    public function flushed(float $now): void
    {
        apcu_store($this->prefix . 'last', $now, self::TTL);
    }

    /**
     * Turns the `dropped` counters into a segment (so the outbox and a crash treat them like counts) and resets them,
     * each with a compare-and-swap so that a concurrent overflow is never lost.
     */
    private function claimDropped(): void
    {
        $taken = [];
        foreach (['dropped_requests', 'dropped_tokens'] as $name) {
            $taken[$name] = 0;
            for ($try = 0; $try < 8; ++$try) {
                $value = apcu_fetch($this->prefix . $name);
                if (!is_int($value) || $value <= 0) {
                    break;
                }

                if (apcu_cas($this->prefix . $name, $value, 0)) {
                    $taken[$name] = $value;

                    break;
                }
            }
        }

        if ($taken['dropped_requests'] + $taken['dropped_tokens'] === 0) {
            return;
        }

        $seq = apcu_inc($this->prefix . 'seq', 1, $ok, self::TTL);
        apcu_store($this->prefix . 'seg:' . (int) $seq, SpoolLines::dropped($taken['dropped_requests'], $taken['dropped_tokens']), self::TTL);
    }

    /**
     * @param list<string> $keys
     */
    private function deleteSegments(array $keys): void
    {
        foreach ($keys as $key) {
            $lines = apcu_fetch($key);
            if (is_string($lines) && apcu_delete($key)) {
                apcu_dec($this->prefix . 'bytes', strlen($lines));
            }
        }
    }

    /**
     * @return array{claims: list<string>, batches: list<UsageBatch>}|null
     */
    private function readOutbox(): ?array
    {
        $data = apcu_fetch($this->prefix . 'outbox');
        if (!is_array($data) || !is_array($data['claims'] ?? null) || !is_array($data['batches'] ?? null)) {
            return null;
        }

        $claims = [];
        foreach ($data['claims'] as $claim) {
            if (is_string($claim)) {
                $claims[] = $claim;
            }
        }

        $batches = [];
        foreach ($data['batches'] as $batch) {
            $batch = UsageBatch::fromArray($batch);
            if ($batch instanceof UsageBatch) {
                $batches[] = $batch;
            }
        }

        return ['claims' => $claims, 'batches' => $batches];
    }

    /**
     * @param list<UsageBatch> $batches
     * @param list<string> $claims
     */
    private function writeOutbox(array $batches, array $claims): void
    {
        if ($batches === [] && $claims === []) {
            apcu_delete($this->prefix . 'outbox');

            return;
        }

        $data = [];
        foreach ($batches as $batch) {
            $data[] = $batch->toArray();
        }

        apcu_store($this->prefix . 'outbox', ['claims' => $claims, 'batches' => $data], self::TTL);
    }

    /**
     * Deletes the keys of other namespaces of this application (a rotated key, another project or period).
     */
    private function purge(): void
    {
        $others = new APCUIterator('/^' . preg_quote(self::PREFIX . $this->application . ':', '/') . '(?!' . preg_quote($this->namespace, '/') . ':)/', APC_ITER_KEY);
        foreach ($others as $key => $entry) {
            apcu_delete($key);
        }
    }

    private function failed(string $reason): void
    {
        $this->logger?->warning('Beacon usage spool unavailable; these counts are lost.', ['reason' => $reason]);
    }
}
