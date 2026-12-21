<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use Closure;
use SensitiveParameter;

use function array_keys;
use function count;
use function intdiv;
use function ksort;
use function microtime;
use function min;
use function preg_match;
use function strlen;

/**
 * In-process sum of the usage between two exports: requests per UTC hour, route name and outcome, and the distinct
 * people tokens of the successful ones (payload version 1 of Beacon's usage ingest).
 *
 * Like the metrics aggregator, it is the one piece of state that intentionally lives across requests in a persistent
 * process, it is bounded and it is emptied by {@see drain()}:
 *
 * - at most `$maxRoutes` (route, hour) entries (≤ {@see MAX_ROUTES}) and {@see MAX_ROUTES_PER_HOUR} per hour; a request
 *   of a route left out is counted in `dropped.requests` (and its person, if any, in `dropped.tokens`);
 * - at most `$maxTokens` distinct tokens (≤ {@see MAX_TOKENS}); a token left out is counted in `dropped.tokens` once
 *   per (route, hour) it was refused for, so that count is an upper bound;
 * - tokens are raw 32-byte HMACs (never an identifier); a route name that Beacon would refuse (not 1–191 printable
 *   ASCII characters) is counted under {@see INVALID_ROUTE}, a request without a route under {@see UNMATCHED}.
 *
 * Worst case about 4 MiB. Hours are whole UTC hours of the Unix clock, so the time zone of PHP never matters.
 * Deliberately not tagged `kernel.reset`.
 *
 * @internal
 */
final class UsageAggregator
{
    public const MAX_ROUTES = 2000;

    public const MAX_ROUTES_PER_HOUR = 500;

    public const MAX_TOKENS = 20000;

    /** Requests that matched no route (404 before routing, a request answered by a listener). */
    public const UNMATCHED = '(unmatched)';

    /** Route names Beacon would refuse (non-ASCII, longer than 191 characters, leading or trailing space). */
    public const INVALID_ROUTE = '(invalid-route-name)';

    /** Beacon's rule for a route name: 1–191 printable ASCII characters, no leading or trailing space. */
    public const ROUTE_PATTERN = '/^[\x21-\x7E](?:[\x20-\x7E]{0,189}[\x21-\x7E])?$/';

    public const OK = 0;

    public const CLIENT_ERROR = 1;

    public const SERVER_ERROR = 2;

    /** @var array<int, array<array-key, array{0: int, 1: int, 2: int, 3: array<string, true>}>> */
    private array $hours = [];

    private int $entries = 0;

    private int $tokens = 0;

    private int $droppedRequests = 0;

    private int $droppedTokens = 0;

    private readonly int $maxRoutes;

    private readonly int $maxTokens;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     */
    public function __construct(int $maxRoutes = self::MAX_ROUTES, int $maxTokens = self::MAX_TOKENS, ?Closure $now = null)
    {
        $this->maxRoutes = min(self::MAX_ROUTES, $maxRoutes);
        $this->maxTokens = min(self::MAX_TOKENS, $maxTokens);
        $this->now       = $now ?? static fn (): float => microtime(true);
    }

    /**
     * Counts one answered request. `$token` (a raw 32-byte HMAC, or null) is kept only for a 1xx–3xx answer.
     */
    public function record(string $route, int $status, #[SensitiveParameter] ?string $token = null): void
    {
        $hour    = intdiv((int) ($this->now)(), 3600) * 3600;
        $route   = $route === '' ? self::UNMATCHED : (preg_match(self::ROUTE_PATTERN, $route) === 1 ? $route : self::INVALID_ROUTE);
        $outcome = $status >= 500 ? self::SERVER_ERROR : ($status >= 400 ? self::CLIENT_ERROR : self::OK);
        if ($outcome !== self::OK || strlen((string) $token) !== 32) {
            $token = null;
        }

        if (!isset($this->hours[$hour][$route])) {
            if ($this->entries >= $this->maxRoutes || count($this->hours[$hour] ?? []) >= self::MAX_ROUTES_PER_HOUR) {
                // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
                ++$this->droppedRequests;
                if ($token !== null) {
                    // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
                    ++$this->droppedTokens;
                }

                return;
            }

            // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
            $this->hours[$hour][$route] = [0, 0, 0, []];
            // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
            ++$this->entries;
        }

        // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
        ++$this->hours[$hour][$route][$outcome];
        if ($token === null || isset($this->hours[$hour][$route][3][$token])) {
            return;
        }

        if ($this->tokens >= $this->maxTokens) {
            // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
            ++$this->droppedTokens;

            return;
        }

        // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
        $this->hours[$hour][$route][3][$token] = true;
        // @igor-ignore - Intentional, bounded aggregate that lives across requests; emptied at every export.
        ++$this->tokens;
    }

    /**
     * Adds counts read back from a shared spool (several processes), with the same bounds as {@see record()}: an entry
     * left out counts its requests in `dropped.requests` and its tokens in `dropped.tokens`.
     *
     * @param list<string> $tokens raw 32-byte tokens of `ok` answers (at most `$ok` of them)
     */
    public function merge(int $hour, string $route, int $ok, int $clientError, int $serverError, #[SensitiveParameter] array $tokens): void
    {
        $route = preg_match(self::ROUTE_PATTERN, $route) === 1 ? $route : self::INVALID_ROUTE;
        if (!isset($this->hours[$hour][$route])) {
            if ($this->entries >= $this->maxRoutes || count($this->hours[$hour] ?? []) >= self::MAX_ROUTES_PER_HOUR) {
                // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
                $this->droppedRequests += $ok + $clientError + $serverError;
                // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
                $this->droppedTokens += count($tokens);

                return;
            }

            // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
            $this->hours[$hour][$route] = [0, 0, 0, []];
            // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
            ++$this->entries;
        }

        // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
        $this->hours[$hour][$route][self::OK] += $ok;
        // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
        $this->hours[$hour][$route][self::CLIENT_ERROR] += $clientError;
        // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
        $this->hours[$hour][$route][self::SERVER_ERROR] += $serverError;
        foreach ($tokens as $token) {
            if (strlen($token) !== 32 || isset($this->hours[$hour][$route][3][$token])) {
                continue;
            }

            if ($this->tokens >= $this->maxTokens) {
                // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
                ++$this->droppedTokens;

                continue;
            }

            // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
            $this->hours[$hour][$route][3][$token] = true;
            // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
            ++$this->tokens;
        }
    }

    /**
     * Adds what another process could not keep (a full spool).
     */
    public function addDropped(int $requests, int $tokens): void
    {
        // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
        $this->droppedRequests += $requests;
        // @igor-ignore - Intentional, bounded aggregate; emptied at every export.
        $this->droppedTokens += $tokens;
    }

    public function isEmpty(): bool
    {
        return $this->entries === 0 && $this->droppedRequests === 0 && $this->droppedTokens === 0;
    }

    /**
     * Returns everything counted since the last drain, hours in ascending order, and empties the aggregate.
     */
    public function drain(): UsageWindow
    {
        $hours = [];
        foreach ($this->hours as $hour => $routes) {
            foreach ($routes as $route => [$ok, $clientError, $serverError, $people]) {
                $hours[$hour][$route] = [$ok, $clientError, $serverError, array_keys($people)];
            }
        }

        ksort($hours);
        $window = new UsageWindow($hours, $this->droppedRequests, $this->droppedTokens);
        $this->reset();

        return $window;
    }

    /**
     * @return array<string, int>
     */
    public function __debugInfo(): array
    {
        return ['entries' => $this->entries, 'tokens' => $this->tokens, 'dropped_requests' => $this->droppedRequests, 'dropped_tokens' => $this->droppedTokens];
    }

    private function reset(): void
    {
        // @igor-ignore - Intentional, bounded aggregate; this is the drain that empties it at every export.
        $this->hours = [];
        // @igor-ignore - Intentional, bounded aggregate; this is the drain that empties it at every export.
        $this->entries = 0;
        // @igor-ignore - Intentional, bounded aggregate; this is the drain that empties it at every export.
        $this->tokens = 0;
        // @igor-ignore - Intentional, bounded aggregate; this is the drain that empties it at every export.
        $this->droppedRequests = 0;
        // @igor-ignore - Intentional, bounded aggregate; this is the drain that empties it at every export.
        $this->droppedTokens = 0;
    }
}
