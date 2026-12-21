<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\Usage;

use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;

use function array_is_list;
use function base64_decode;
use function count;
use function count_chars;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function preg_match;
use function strlen;
use function strtr;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * Test copy of the rules of Beacon's `UsageBatchParser` (symfony-beacon `feat/1.219.0-platform-usage` at ee6a944,
 * `src/Usage/Application/Ingest/UsageBatchParser.php`, payload version 1): every batch the bundle builds must pass it.
 * A refusal throws with the rule that failed.
 */
final class BeaconUsageRules
{
    public const MAX_BYTES = 524288;

    /**
     * @return array{entries: int, tokens: int, dropped_requests: int, dropped_tokens: int}
     */
    public static function check(string $body, DateTimeImmutable $now): array
    {
        if (strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('413 too large');
        }

        $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data) || array_is_list($data)) {
            throw new RuntimeException('400 not an object');
        }

        if (($data['version'] ?? null) !== 1) {
            throw new RuntimeException('422 version');
        }

        if (!is_string($data['batch_id'] ?? null) || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $data['batch_id']) !== 1) {
            throw new RuntimeException('422 batch_id');
        }

        $hours = $data['hours'] ?? null;
        if (!is_array($hours) || !array_is_list($hours) || $hours === [] || count($hours) > 48) {
            throw new RuntimeException('422 hours');
        }

        $utc     = new DateTimeZone('UTC');
        $current = $now->setTimezone($utc)->setTime((int) $now->setTimezone($utc)->format('G'), 0);
        $oldest  = $current->modify('-48 hours');
        // Beacon 1.219: an hour may start up to 5 minutes after Beacon's clock.
        $ahead   = $now->setTimezone($utc)->modify('+5 minutes');
        $entries = 0;
        $tokens  = 0;
        foreach ($hours as $hour) {
            if (!is_array($hour) || !is_string($hour['hour'] ?? null) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:00:00(?:\.0+)?Z$/', $hour['hour']) !== 1) {
                throw new RuntimeException('422 hour');
            }

            $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH', substr($hour['hour'], 0, 13), $utc);
            if ($start === false || $start > $ahead || $start < $oldest) {
                throw new RuntimeException('422 hour out of range');
            }

            $routes = $hour['routes'] ?? null;
            if (!is_array($routes) || !array_is_list($routes) || count($routes) > 500) {
                throw new RuntimeException('422 routes');
            }

            $entries += count($routes);
            if ($entries > 2000) {
                throw new RuntimeException('422 routes per batch');
            }

            foreach ($routes as $route) {
                if (!is_array($route) || !is_string($route['route'] ?? null) || preg_match('/^[\x21-\x7E](?:[\x20-\x7E]{0,189}[\x21-\x7E])?$/', $route['route']) !== 1) {
                    throw new RuntimeException('422 route');
                }

                foreach (['ok', 'client_error', 'server_error'] as $count) {
                    $value = $route[$count] ?? 0;
                    if (!is_int($value) || $value < 0 || $value > 1000000000) {
                        throw new RuntimeException('422 count');
                    }
                }

                $people = $route['people'] ?? [];
                if (!is_array($people) || !array_is_list($people) || count($people) > ($route['ok'] ?? 0)) {
                    throw new RuntimeException('422 people');
                }

                foreach ($people as $token) {
                    if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
                        throw new RuntimeException('422 token');
                    }

                    $bytes = base64_decode(strtr($token, '-_', '+/'), true);
                    if (!is_string($bytes) || strlen($bytes) !== 32 || count(count_chars($bytes, 1)) < 16) {
                        throw new RuntimeException('422 token entropy');
                    }
                }

                $tokens += count($people);
                if ($tokens > 20000) {
                    throw new RuntimeException('422 tokens per batch');
                }
            }
        }

        $dropped = $data['dropped'] ?? [];
        if (!is_array($dropped)) {
            throw new RuntimeException('422 dropped');
        }

        foreach (['requests', 'tokens'] as $key) {
            $value = $dropped[$key] ?? 0;
            if (!is_int($value) || $value < 0 || $value > 1000000000) {
                throw new RuntimeException('422 dropped');
            }
        }

        return ['entries' => $entries, 'tokens' => $tokens, 'dropped_requests' => (int) ($dropped['requests'] ?? 0), 'dropped_tokens' => (int) ($dropped['tokens'] ?? 0)];
    }
}
