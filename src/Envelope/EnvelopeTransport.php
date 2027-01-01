<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Envelope;

use InvalidArgumentException;
use Nowo\Beacon\Transport\IngestResponseHandler;
use Nowo\Beacon\Transport\TransportResult as CoreTransportResult;
use Nowo\BeaconBundle\Client\ClientUserAgent;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Ingest\IngestPathResolver;
use Nowo\BeaconBundle\Ingest\IngestPaths;
use Nowo\BeaconBundle\Monolog\BeaconMonologHandler;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TimeoutExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Throwable;

use function get_debug_type;
use function is_string;

/**
 * Synchronous HTTP transport that POSTs Envelope bodies to Beacon ingest.
 *
 * Same request as beacon-php's `SymfonyHttpClientTransport`: one POST with `X-Beacon-Auth` (`beacon_key` +
 * `beacon_secret`, the only place the secret is sent since 1.21), the bundle's `User-Agent`, `timeout` /
 * `max_duration`, redirects never followed (a 3xx is a failed send), `verify_peer` / `verify_host` always explicit
 * ({@see ExplicitTlsHttpClient}). Responses are logged by beacon-php's {@see IngestResponseHandler} (same messages and
 * context keys as before; transport error texts have the secret removed) and never throw.
 *
 * {@see startRequest()} / {@see finalizeResponse()} split the same request for {@see AsyncEnvelopeTransport}.
 *
 * Ingest path (1.23): the versioned `/api/ingest/v1/{projectId}/envelope/` by default; with `ingest_paths: auto` a
 * 404 / 405 there re-sends the same body once to the legacy `/api/{projectId}/envelope/` and the
 * {@see IngestPathResolver} remembers the target's answer (a known-versioned target that answers 404 / 405 self-heals the
 * same way). No other status is re-sent here (5xx retries stay with the retrying HTTP client). Log records carry the
 * URL actually used in `url`.
 *
 * With an {@see EnvelopePause} (1.31, `transport.pause`), an Envelope for a destination that is paused is dropped before
 * any request, and every outcome is reported to the pause.
 */
final class EnvelopeTransport implements EnvelopeTransportInterface
{
    /**
     * Context key (value `true`) set on every log record this transport writes.
     *
     * {@see BeaconMonologHandler} skips flagged records: forwarding
     * "Beacon ingest transport failed." to Beacon would queue a new send to the same unreachable
     * receiver, fail again and log again — one endless chain per failure while the receiver is down.
     */
    public const LOG_CONTEXT_FLAG = IngestResponseHandler::LOG_CONTEXT_FLAG;

    private readonly string $clientName;

    private readonly HttpClientInterface $tlsHttpClient;

    private readonly IngestResponseHandler $responses;

    private readonly IngestPathResolver $ingestPaths;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly BeaconDsn $dsn,
        private readonly bool $verifyPeer = true,
        private readonly float $timeout = 5.0,
        private readonly ?LoggerInterface $logger = null,
        ?string $clientName = null,
        ?IngestPathResolver $ingestPaths = null,
        private readonly ?EnvelopePause $pause = null,
    ) {
        $this->clientName    = $clientName ?? ClientUserAgent::resolve();
        $this->tlsHttpClient = new ExplicitTlsHttpClient($this->httpClient, $this->verifyPeer);
        $this->responses     = new IngestResponseHandler($this->dsn->toCoreDsn(), $this->logger);
        $this->ingestPaths   = $ingestPaths ?? new IngestPathResolver();
    }

    /**
     * {@inheritdoc}
     */
    public function send(string $envelopeBody): bool
    {
        return $this->sendDetailed($envelopeBody)->isAccepted();
    }

    /**
     * POST an Envelope and return status / error details (for diagnostics).
     */
    public function sendDetailed(string $envelopeBody): TransportResult
    {
        if ($this->pause?->drops($this->dsn) === true) {
            return new TransportResult(false, null, 'Beacon did not take the last requests: Envelopes are paused and this one was dropped.');
        }

        $versioned = $this->ingestPaths->useVersioned($this->dsn);
        $response  = $this->request($envelopeBody, $versioned);
        if ($response instanceof CoreTransportResult) {
            return $this->fromCore($response);
        }

        return $this->finalizeStarted($response, $versioned, $envelopeBody);
    }

    /**
     * Envelope URL the next send starts with (versioned or legacy, see {@see IngestPathResolver}).
     */
    public function getEnvelopeUrl(): string
    {
        return IngestPaths::envelopeUrl($this->dsn, $this->ingestPaths->useVersioned($this->dsn));
    }

    /**
     * Start the HTTP POST without reading the status (used by async transport). It goes to the path the next send
     * starts with; prefer {@see startProbeAwareRequest()}, which keeps what a legacy retry needs.
     *
     * @internal
     */
    public function startRequest(string $envelopeBody): ?ResponseInterface
    {
        if ($this->pause?->drops($this->dsn) === true) {
            return null;
        }

        $response = $this->request($envelopeBody, $this->ingestPaths->useVersioned($this->dsn));

        return $response instanceof ResponseInterface ? $response : null;
    }

    /**
     * Start the HTTP POST and return what {@see finalizeStarted()} needs: the response, whether it went to the
     * versioned path, and the body when a legacy resend is possible (versioned path in auto mode; null otherwise). The
     * body is the same string the running request already references, so keeping it costs no copy.
     *
     * @internal
     *
     * @return array{0: ResponseInterface, 1: bool, 2: string|null}|null null when the request could not start (logged) or the destination is paused
     */
    public function startProbeAwareRequest(string $envelopeBody): ?array
    {
        if ($this->pause?->drops($this->dsn) === true) {
            return null;
        }

        $versioned = $this->ingestPaths->useVersioned($this->dsn);
        $response  = $this->request($envelopeBody, $versioned);
        $keep      = $versioned && $this->ingestPaths->mayFallBack() ? $envelopeBody : null;

        return $response instanceof ResponseInterface ? [$response, $versioned, $keep] : null;
    }

    /**
     * Read the status of a started request; when it went to the versioned path in auto mode and the route is missing
     * (404 / 405, also on a target known as versioned: self-heal), re-send `$bodyForFallback` once to the legacy path.
     * Logs exactly one outcome, with the URL actually used.
     *
     * @internal
     */
    public function finalizeStarted(ResponseInterface $response, bool $versioned, ?string $bodyForFallback): TransportResult
    {
        if ($versioned && $bodyForFallback !== null) {
            $status = $this->statusOf($response);
            if ($status !== null && $this->ingestPaths->versionedAnswered($this->dsn, $status)) {
                $response->cancel();
                $legacy = $this->request($bodyForFallback, false);
                if ($legacy instanceof CoreTransportResult) {
                    return $this->fromCore($legacy);
                }

                $legacyStatus = $this->statusOf($legacy);
                if ($legacyStatus !== null) {
                    $this->ingestPaths->legacyAnswered($this->dsn, $legacyStatus);
                }

                return $this->finalizeResponseDetailed($legacy);
            }
        }

        return $this->finalizeResponseDetailed($response);
    }

    /**
     * Start one POST to the versioned or legacy envelope URL; a failure to start is logged and returned.
     */
    private function request(string $envelopeBody, bool $versioned): ResponseInterface|CoreTransportResult
    {
        // Same request as beacon-php's SymfonyHttpClientTransport::send().
        $options = [
            'headers' => [
                'Content-Type'  => 'application/x-beacon-envelope',
                'User-Agent'    => $this->clientName,
                'X-Beacon-Auth' => $this->dsn->getBeaconAuthHeader(),
            ],
            'body'         => $envelopeBody,
            'timeout'      => $this->timeout,
            'max_duration' => $this->timeout,
            // Never follow a redirect: it would carry the Beacon credentials to another host.
            'max_redirects' => 0,
        ];

        if ($this->pause?->isCounting($this->dsn) === true) {
            $options['user_data'] = BoundedRetryAfterStrategy::SINGLE_ATTEMPT;
        }

        $url = IngestPaths::envelopeUrl($this->dsn, $versioned);
        try {
            return $this->tlsHttpClient->request('POST', $url, $options);
        } catch (Throwable $exception) {
            return $this->failure($this->handlerFor($url), $exception, null);
        }
    }

    /**
     * Log a request without an HTTP answer. No connection (refused, DNS, TLS, connect timeout) starts the pause at once;
     * a request that was sent and got no answer may be the fault of that Envelope, so it only counts. An invalid HTTP
     * client option says nothing about the server (Symfony's exception for it is a transport exception too).
     */
    private function failure(IngestResponseHandler $responses, Throwable $exception, ?ResponseInterface $response): CoreTransportResult
    {
        if ($exception instanceof TransportExceptionInterface && !$exception instanceof InvalidArgumentException) {
            $this->pause?->failed($this->dsn, get_debug_type($exception), atOnce: !self::wasSent($exception, $response));
        }

        return $responses->fromFailure($exception);
    }

    /**
     * Whether the request left for the server before it failed. The exception does not tell: curl reports a connect
     * timeout and a slow answer alike. `request_size` (curl) is 0 until there is a connection, TLS included; other
     * clients only have the connect time. When nothing is known, a timeout counts as sent.
     */
    private static function wasSent(Throwable $exception, ?ResponseInterface $response): bool
    {
        if (!$response instanceof ResponseInterface) {
            return false;
        }

        $size = $response->getInfo('request_size');
        if ($size !== null) {
            return $size > 0 || $response->getInfo('size_upload') > 0;
        }

        $connected = $response->getInfo('connect_time');

        return $connected !== null ? $connected > 0 : $exception instanceof TimeoutExceptionInterface;
    }

    /**
     * HTTP status without logging, or null on a transport failure (no HTTP answer).
     */
    private function statusOf(ResponseInterface $response): ?int
    {
        try {
            return $response->getStatusCode();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Read status / log rejection for a previously started response.
     *
     * @internal
     */
    public function finalizeResponse(ResponseInterface $response): bool
    {
        return $this->finalizeResponseDetailed($response)->isAccepted();
    }

    /**
     * Read status / log rejection and return a structured result.
     *
     * @internal
     */
    public function finalizeResponseDetailed(ResponseInterface $response): TransportResult
    {
        $url       = $response->getInfo('url');
        $responses = $this->handlerFor(is_string($url) ? $url : null);
        try {
            $status = $response->getStatusCode();
        } catch (Throwable $exception) {
            return $this->fromCore($this->failure($responses, $exception, $response));
        }

        // @igor-ignore - Per-call header reader passed to the pause and the handler and dropped; nothing is stored on the service.
        $header = static function (string $name) use ($response): ?string {
            try {
                return $response->getHeaders(false)[$name][0] ?? null;
            } catch (Throwable) {
                return null;
            }
        };
        $this->pause?->answered($this->dsn, $status, static fn (): ?string => $header('retry-after'));

        return $this->fromCore($responses->fromStatus($status, $header));
    }

    /**
     * {@inheritdoc}
     */
    public function getDsn(): BeaconDsn
    {
        return $this->dsn;
    }

    /**
     * Response handler whose log records carry `$url` (the URL actually used, audit LO-I2) instead of beacon-php's
     * legacy envelope URL. Built per call; nothing is stored on the service.
     */
    private function handlerFor(?string $url): IngestResponseHandler
    {
        if ($url === null || !$this->logger instanceof LoggerInterface) {
            return $this->responses;
        }

        return new IngestResponseHandler($this->dsn->toCoreDsn(), new UsedUrlLogger($this->logger, $url));
    }

    private function fromCore(CoreTransportResult $result): TransportResult
    {
        // As before, an error text only accompanies transport failures (no HTTP status); a 3xx keeps a null text.
        return new TransportResult($result->accepted, $result->statusCode, $result->statusCode === null ? $result->errorMessage : null);
    }
}
