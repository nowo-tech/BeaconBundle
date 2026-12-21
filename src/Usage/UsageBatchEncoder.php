<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use Closure;

use function array_slice;
use function base64_encode;
use function bin2hex;
use function count;
use function gmdate;
use function intdiv;
use function json_encode;
use function max;
use function random_bytes;
use function rtrim;
use function strlen;
use function strtr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const PHP_INT_MAX;

/**
 * Builds the JSON batches of Beacon's usage ingest, payload version 1 (`POST /api/ingest/v1/{projectId}/usage`):
 *
 * ```json
 * {"version":1,"batch_id":"…","hours":[{"hour":"2026-12-21T10:00:00Z","routes":[{"route":"invoice_show","ok":120,
 *  "client_error":3,"server_error":0,"people":["<43-char base64url token>"]}]}],"dropped":{"requests":0,"tokens":0}}
 * ```
 *
 * - Hours older than the oldest hour Beacon accepts are left out (they would refuse the whole batch).
 * - Each body stays under {@see MAX_BODY_BYTES} (Beacon accepts 512 KiB): a window is split into several batches, each
 *   with its own id; a route whose people alone do not fit is split across batches with `ok` divided so that every
 *   part keeps `count(people) ≤ ok` (Beacon adds the parts of one hour up).
 * - `dropped` rides in the last batch, the one with the latest hour (Beacon books it there under `(other)`).
 * - `people` is present only on an entry that has tokens.
 *
 * @internal
 */
final class UsageBatchEncoder
{
    public const VERSION = 1;

    /** Beacon's limit is 524 288 bytes; this leaves room for the estimate's rounding. */
    public const MAX_BODY_BYTES = 491520;

    /** `{"hour":"YYYY-MM-DDTHH:00:00Z","routes":[]},` */
    private const HOUR_BYTES = 46;

    /** `"<43 chars>",` */
    private const TOKEN_BYTES = 46;

    /** `{"version":1,"batch_id":"<≤64>","hours":[],"dropped":{"requests":<≤20>,"tokens":<≤20>}}` */
    private const ENVELOPE_BYTES = 200;

    /** @var Closure(): string */
    private readonly Closure $newId;

    /**
     * @param (Closure(): string)|null $newId batch id generator (8–64 characters of `A-Z a-z 0-9 _ -`); injectable for tests
     */
    public function __construct(?Closure $newId = null, private readonly int $maxBodyBytes = self::MAX_BODY_BYTES)
    {
        $this->newId = $newId ?? static fn (): string => bin2hex(random_bytes(16));
    }

    /**
     * Batches of a drained window; hours before `$oldestHour` (Unix seconds) are left out.
     *
     * @return list<UsageBatch>
     */
    public function encode(UsageWindow $window, int $oldestHour): array
    {
        $entries = [];
        foreach ($window->hours as $hour => $routes) {
            if ($hour < $oldestHour) {
                continue;
            }

            foreach ($routes as $route => [$ok, $clientError, $serverError, $people]) {
                $tokens = [];
                foreach ($people as $raw) {
                    $tokens[] = self::token($raw);
                }

                $entries[] = ['hour' => $hour, 'route' => (string) $route, 'ok' => $ok, 'client_error' => $clientError, 'server_error' => $serverError, 'people' => $tokens];
            }
        }

        return $this->pack($entries, $window->droppedRequests, $window->droppedTokens, $this->maxBodyBytes);
    }

    /**
     * Splits a batch Beacon refused as too large (413) into smaller ones, each with a new id (the refused one was not
     * stored). Returns an empty list when it cannot be split.
     *
     * @return list<UsageBatch>
     */
    public function split(UsageBatch $batch): array
    {
        $parts = $this->pack($batch->entries, $batch->droppedRequests, $batch->droppedTokens, intdiv(strlen($batch->body), 2));

        return count($parts) > 1 ? $parts : [];
    }

    /**
     * `base64url_nopad` of a raw 32-byte HMAC: 43 characters.
     */
    public static function token(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * @param list<array{hour: int, route: string, ok: int, client_error: int, server_error: int, people: list<string>}> $entries
     *
     * @return list<UsageBatch>
     */
    private function pack(array $entries, int $droppedRequests, int $droppedTokens, int $maxBytes): array
    {
        if ($entries === []) {
            return [];
        }

        $budget  = max(1024, $maxBytes - self::ENVELOPE_BYTES);
        $batches = [];
        $current = [];
        $size    = 0;
        $hours   = [];
        foreach ($entries as $entry) {
            foreach ($this->fit($entry, $budget) as $part) {
                $partSize = $this->entrySize($part) + (isset($hours[$part['hour']]) ? 0 : self::HOUR_BYTES);
                if ($current !== [] && $size + $partSize > $budget) {
                    $batches[] = $current;
                    $current   = [];
                    $size      = 0;
                    $hours     = [];
                    $partSize  = $this->entrySize($part) + self::HOUR_BYTES;
                }

                $current[]            = $part;
                $size                += $partSize;
                $hours[$part['hour']] = true;
            }
        }

        $batches[] = $current;
        $last      = count($batches) - 1;
        $result    = [];
        foreach ($batches as $index => $batch) {
            $result[] = $this->batch($batch, $index === $last ? $droppedRequests : 0, $index === $last ? $droppedTokens : 0);
        }

        return $result;
    }

    /**
     * The entry itself when it fits in one batch, otherwise parts of it with at most as many tokens as fit, the `ok`
     * count divided so that each part keeps `count(people) ≤ ok` (the errors ride in the last part).
     *
     * @param array{hour: int, route: string, ok: int, client_error: int, server_error: int, people: list<string>} $entry
     *
     * @return list<array{hour: int, route: string, ok: int, client_error: int, server_error: int, people: list<string>}>
     */
    private function fit(array $entry, int $budget): array
    {
        if ($this->entrySize($entry) + self::HOUR_BYTES <= $budget) {
            return [$entry];
        }

        $base     = $this->entrySize([...$entry, 'people' => []]) + self::HOUR_BYTES;
        $perPart  = max(1, intdiv($budget - $base, self::TOKEN_BYTES));
        $people   = $entry['people'];
        $parts    = [];
        $okLeft   = $entry['ok'];
        $total    = count($people);
        for ($offset = 0; $offset < $total; $offset += $perPart) {
            $chunk = array_slice($people, $offset, $perPart);
            if ($offset + $perPart >= $total) {
                $parts[] = [...$entry, 'ok' => $okLeft, 'people' => $chunk];

                break;
            }

            $okLeft -= count($chunk);
            $parts[] = [...$entry, 'ok' => count($chunk), 'client_error' => 0, 'server_error' => 0, 'people' => $chunk];
        }

        return $parts;
    }

    /**
     * Upper bound of the bytes an entry adds to the body.
     *
     * @param array{hour: int, route: string, ok: int, client_error: int, server_error: int, people: list<string>} $entry
     */
    private function entrySize(array $entry): int
    {
        $people = count($entry['people']);

        // `{"route":…,"ok":…,"client_error":…,"server_error":…,"people":[…]},`
        return strlen(json_encode($entry['route'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) + 3 * 11 + 70 + $people * self::TOKEN_BYTES;
    }

    /**
     * @param list<array{hour: int, route: string, ok: int, client_error: int, server_error: int, people: list<string>}> $entries
     */
    private function batch(array $entries, int $droppedRequests, int $droppedTokens): UsageBatch
    {
        $hours  = [];
        $oldest = PHP_INT_MAX;
        foreach ($entries as $entry) {
            $route = ['route' => $entry['route'], 'ok' => $entry['ok'], 'client_error' => $entry['client_error'], 'server_error' => $entry['server_error']];
            if ($entry['people'] !== []) {
                $route['people'] = $entry['people'];
            }

            $hours[$entry['hour']][] = $route;
            $oldest                  = $entry['hour'] < $oldest ? $entry['hour'] : $oldest;
        }

        $payloadHours = [];
        foreach ($hours as $hour => $routes) {
            $payloadHours[] = ['hour' => gmdate('Y-m-d\TH:00:00\Z', $hour), 'routes' => $routes];
        }

        $id   = ($this->newId)();
        $body = json_encode([
            'version'  => self::VERSION,
            'batch_id' => $id,
            'hours'    => $payloadHours,
            'dropped'  => ['requests' => $droppedRequests, 'tokens' => $droppedTokens],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new UsageBatch($id, $body, $entries, $droppedRequests, $droppedTokens, $oldest);
    }
}
