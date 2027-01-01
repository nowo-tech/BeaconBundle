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
 * any request, and every outcome is reported to the pause. The one Envelope that probes a pause that has run out is
 * sent without retries (1.31.1).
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
        if ($this->pause?->isBusy() === true) {
            return new TransportResult(false, null, 'The Envelope was created while the pause called the cache or the logger: it was dropped, sending it would call them again.');
        }

        $admission = $this->admit();
        if ($admission === EnvelopePause::DROP) {
            return new TransportResult(false, null, 'Beacon did not take the last requests: Envelopes are paused and this one was dropped.');
        }

        $versioned = $this->ingestPaths->useVersioned($this->dsn);
        $response  = $this->request($envelopeBody, $versioned, $admission === EnvelopePause::PROBE);
        if ($response instanceof CoreTransportResult) {
            return $this->fromCore($response);
        }

        return $this->finalizeStarted($response, $versioned, $envelopeBody, $admission === EnvelopePause::PROBE);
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
     *
     * @phpstan-impure
     */
    public function startRequest(string $envelopeBody): ?ResponseInterface
    {
        $admission = $this->admit();
        if ($admission === EnvelopePause::DROP) {
            return null;
        }

        $response = $this->request($envelopeBody, $this->ingestPaths->useVersioned($this->dsn), $admission === EnvelopePause::PROBE);

        return $response instanceof ResponseInterface ? $response : null;
    }

    /**
     * Start the HTTP POST and return what {@see finalizeStarted()} needs: the response, whether it went to the
     * versioned path, the body when a legacy resend is possible (versioned path in auto mode; null otherwise), and
     * whether it is the probe of a pause (1.31.1: its legacy resend has no retries either). The body is the same string
     * the running request already references, so keeping it costs no copy.
     *
     * @internal
     *
     * @return array{0: ResponseInterface, 1: bool, 2: string|null, 3: bool}|null null when the request could not start (logged) or the destination is paused
     */
    public function startProbeAwareRequest(string $envelopeBody): ?array
    {
        $admission = $this->admit();
        if ($admission === EnvelopePause::DROP) {
            return null;
        }

        $versioned = $this->ingestPaths->useVersioned($this->dsn);
        $probe     = $admission === EnvelopePause::PROBE;
        $response  = $this->request($envelopeBody, $versioned, $probe);
        $keep      = $versioned && $this->ingestPaths->mayFallBack() ? $envelopeBody : null;

        return $response instanceof ResponseInterface ? [$response, $versioned, $keep, $probe] : null;
    }

    /**
     * Read the status of a started request; when it went to the versioned path in auto mode and the route is missing
     * (404 / 405, also on a target known as versioned: self-heal), re-send `$bodyForFallback` once to the legacy path.
     * Logs exactly one outcome, with the URL actually used.
     *
     * @internal
     *
     * @param bool $probe the request is the probe of a pause: the legacy resend is not retried either
     */
    public function finalizeStarted(ResponseInterface $response, bool $versioned, ?string $bodyForFallback, bool $probe = false): TransportResult
    {
        if ($versioned && $bodyForFallback !== null) {
            $status = $this->statusOf($response);
            if ($status !== null && $this->ingestPaths->versionedAnswered($this->dsn, $status)) {
                $response->cancel();
                $legacy = $this->request($bodyForFallback, false, $probe);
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
     * {@see EnvelopePause::admit()}, or {@see EnvelopePause::SEND} without a pause.
     */
    private function admit(): int
    {
        return $this->pause?->admit($this->dsn) ?? EnvelopePause::SEND;
    }

    /**
     * Start one POST to the versioned or legacy envelope URL; a failure to start is logged and returned.
     *
     * @param bool $probe the probe of a pause that has run out: no retries
     */
    private function request(string $envelopeBody, bool $versioned, bool $probe = false): ResponseInterface|CoreTransportResult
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

        if ($probe || $this->pause?->isCounting($this->dsn) === true) {
            $options['user_data'] = BoundedRetryAfterStrategy::SINGLE_ATTEMPT;
        }

        $url = IngestPaths::envelopeUrl($this->dsn, $versioned);
        try {
            return $this->tlsHttpClient->request('POST', $url, $options);
        } catch (Throwable $exception) {
            return $this->failure($this->handlerFor($url), $exception);
        }
    }

    /**
     * Log a request without an HTTP answer. Each one counts as one failure for the pause (no connection, DNS, TLS, no
     * answer in time; 1.31.1: a refused connection no longer pauses at once). An invalid HTTP client option says
     * nothing about the server (Symfony's exception for it is a transport exception too).
     */
    private function failure(IngestResponseHandler $responses, Throwable $exception): CoreTransportResult
    {
        if ($exception instanceof TransportExceptionInterface && !$exception instanceof InvalidArgumentException) {
            $this->pause?->failed($this->dsn, get_debug_type($exception), atOnce: false);
        }

        return $responses->fromFailure($exception);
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
            return $this->fromCore($this->failure($responses, $exception));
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
