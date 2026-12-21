<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage\Spool;

use JsonException;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatchEncoder;
use Nowo\BeaconBundle\Usage\UsageWindow;
use SensitiveParameter;

use function array_is_list;
use function base64_decode;
use function count;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function strlen;
use function strtr;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;

/**
 * Text form of usage counts in a spool file: one JSON array per line, `[hour, route, ok, client_error, server_error,
 * [token, …]]` (base64url tokens) or `["dropped", requests, tokens]`. Reading validates every value; a line that is not
 * one of these is ignored.
 *
 * @internal
 */
final class SpoolLines
{
    public const DROPPED = 'dropped';

    private const TOKEN = '/^[A-Za-z0-9_-]{43}$/';

    private const MAX_COUNT = 1000000000;

    /**
     * Lines of a window (empty string for an empty window).
     */
    public static function encode(UsageWindow $window): string
    {
        $lines = '';
        foreach ($window->hours as $hour => $routes) {
            foreach ($routes as $route => [$ok, $clientError, $serverError, $people]) {
                $tokens = [];
                foreach ($people as $raw) {
                    $tokens[] = UsageBatchEncoder::token($raw);
                }

                $lines .= json_encode([$hour, (string) $route, $ok, $clientError, $serverError, $tokens], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            }
        }

        if ($window->droppedRequests > 0 || $window->droppedTokens > 0) {
            $lines .= self::dropped($window->droppedRequests, $window->droppedTokens);
        }

        return $lines;
    }

    /**
     * The line that only counts what could not be kept.
     */
    public static function dropped(int $requests, int $tokens): string
    {
        return json_encode([self::DROPPED, $requests, $tokens], JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Number of requests and people tokens in a window (what a full spool reports as dropped).
     *
     * @return array{0: int, 1: int}
     */
    public static function totals(UsageWindow $window): array
    {
        $requests = $window->droppedRequests;
        $tokens   = $window->droppedTokens;
        foreach ($window->hours as $routes) {
            foreach ($routes as [$ok, $clientError, $serverError, $people]) {
                $requests += $ok + $clientError + $serverError;
                $tokens += count($people);
            }
        }

        return [$requests, $tokens];
    }

    /**
     * Adds every valid line of `$text` to the aggregator.
     */
    public static function read(#[SensitiveParameter] string $text, UsageAggregator $aggregator): void
    {
        foreach (explode("\n", $text) as $line) {
            if ($line === '') {
                continue;
            }

            try {
                $row = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                continue;
            }

            if (!is_array($row) || !array_is_list($row)) {
                continue;
            }

            if (count($row) === 3 && $row[0] === self::DROPPED && self::isCount($row[1]) && self::isCount($row[2])) {
                $aggregator->addDropped($row[1], $row[2]);

                continue;
            }

            $tokens = count($row) === 6 ? self::tokens($row[5]) : null;
            if ($tokens === null || !is_int($row[0]) || $row[0] < 0 || $row[0] % 3600 !== 0 || !is_string($row[1])
                || !self::isCount($row[2]) || !self::isCount($row[3]) || !self::isCount($row[4]) || count($tokens) > $row[2]) {
                continue;
            }

            $aggregator->merge($row[0], $row[1], $row[2], $row[3], $row[4], $tokens);
        }
    }

    /**
     * Raw tokens of a list of base64url tokens, or null when one is not a token.
     *
     * @return list<string>|null
     */
    public static function tokens(#[SensitiveParameter] mixed $list): ?array
    {
        if (!is_array($list) || !array_is_list($list)) {
            return null;
        }

        $raw = [];
        foreach ($list as $token) {
            $bytes = is_string($token) && preg_match(self::TOKEN, $token) === 1 ? base64_decode(strtr($token, '-_', '+/'), true) : false;
            if (!is_string($bytes) || strlen($bytes) !== 32) {
                return null;
            }

            $raw[] = $bytes;
        }

        return $raw;
    }

    private static function isCount(mixed $value): bool
    {
        return is_int($value) && $value >= 0 && $value <= self::MAX_COUNT;
    }
}
