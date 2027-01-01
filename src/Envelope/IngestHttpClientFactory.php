<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use Symfony\Component\HttpClient\Retry\GenericRetryStrategy;
use Symfony\Component\HttpClient\RetryableHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function array_values;

/**
 * Builds the HTTP client used for Envelope ingest (`transport.retry`).
 *
 * A server error from Beacon (by default 500, 502, 503, 504) is retried after a wait that grows with each attempt
 * (`delay_ms` × `multiplier`ⁿ, bounded by `max_delay_ms`, varied by `jitter`); a `Retry-After` header takes
 * precedence. With `$boundRetryAfter` (synchronous sends, and every send while `transport.pause` is on) a `Retry-After` longer than
 * `max_delay_ms` ends the retries instead of blocking the process ({@see BoundedRetryAfterStrategy}); with the pause off,
 * background sends keep honouring the full `Retry-After`. The strategy retries no transport error, but RetryableHttpClient does not ask it
 * when the client reports an empty `primary_ip`: a host name that does not resolve is tried 1 + `$maxRetries` times, and
 * a refused connection may be too, depending on the HTTP client. Beacon stores one event per `event_id`, so a retried POST does not duplicate events.
 */
final class IngestHttpClientFactory
{
    /**
     * Wrap the client in a {@see RetryableHttpClient}, or return it unchanged when retries are disabled.
     *
     * @param list<int> $statusCodes
     * @param bool $boundRetryAfter True for the client of synchronous sends, and for every client with the pause on: decline a retry whose `Retry-After` exceeds `$maxDelayMs`
     */
    public static function create(
        HttpClientInterface $httpClient,
        int $maxRetries = 2,
        int $delayMs = 500,
        float $multiplier = 2.0,
        int $maxDelayMs = 5000,
        float $jitter = 0.1,
        array $statusCodes = [500, 502, 503, 504],
        bool $boundRetryAfter = false,
    ): HttpClientInterface {
        if ($maxRetries <= 0 || $statusCodes === []) {
            return $httpClient;
        }

        // A plain list of codes retries them for every method (POST included).
        $strategy = new GenericRetryStrategy(array_values($statusCodes), $delayMs, $multiplier, $maxDelayMs, $jitter);
        if ($boundRetryAfter) {
            $strategy = new BoundedRetryAfterStrategy($strategy, $maxDelayMs);
        }

        return new RetryableHttpClient($httpClient, $strategy, $maxRetries);
    }
}
