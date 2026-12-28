<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Credentials;

use Closure;
use DateTimeImmutable;
use LogicException;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\DsnCheck;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyReporter;
use Nowo\BeaconBundle\Dsn\InvalidBeaconDsnException;
use Nowo\BeaconBundle\Envelope\EnvelopeTransport;
use Nowo\BeaconBundle\Messenger\RemoteRetry\WorkerKey;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use function hash_equals;
use function implode;
use function in_array;
use function is_string;
use function max;
use function microtime;
use function trim;

/**
 * Effective Beacon credentials at runtime: the {@see BeaconCredentialsProviderInterface} record merged over the
 * configured `nowo_beacon.dsn` / `messenger.remote_retry.worker_key` (provider value wins; a missing, invalid or
 * unreadable provider value falls back to the configured one; neither: reporting is off).
 *
 * - Runtime only: nothing is read at container compile time, and the provider is consulted only once {@see arm()} ran
 *   (first request, console command or Messenger worker start), so errors raised while the kernel boots use the
 *   configuration. A call made while the provider is being read (its own logging, for instance) gets the last
 *   snapshot or the configuration, never a nested provider call.
 * - Cached for `credentials_cache_ttl` seconds (0 = every use re-reads the provider). The cache holds no request or user
 *   data and expires by time, so a FrankenPHP worker with the kernel kept alive and never reset picks up a rotation
 *   within the TTL; {@see reset()} (tagged `kernel.reset`) and {@see invalidate()} (settings changed) only make it
 *   expire now. It does not implement ResetInterface on purpose: a reset must never forget the credentials version
 *   (clients compare it) nor the provider-armed flag, so correctness never depends on the resetter.
 * - Never throws: a provider exception is logged once (class only, never its message) until a read succeeds again.
 *
 * Every log record carries {@see EnvelopeTransport::LOG_CONTEXT_FLAG}, so the Monolog handler never forwards it.
 */
final class BeaconCredentialsResolver
{
    public const DEFAULT_CACHE_TTL = 60;

    /**
     * Longest accepted lifetime of a previous value (30 days from now): a later expiry is ignored, so a replaced key
     * always stops working (audit NS-L1).
     */
    public const MAX_PREVIOUS_LIFETIME = 2592000;

    /** Minimum seconds between two forced refreshes ({@see refresh()}, used after an HTTP 401). */
    public const REFRESH_BACKOFF = 5.0;

    private readonly SensitiveParameterValue $configDsn;

    private readonly SensitiveParameterValue $configWorkerKey;

    private ?ResolvedBeaconCredentials $current = null;

    private ?BeaconCredentialsProviderInterface $builtProvider = null;

    private float $expiresAt = 0.0;

    private ?float $lastRefreshAt = null;

    private int $generation = 0;

    private ?SensitiveParameterValue $fingerprint = null;

    private bool $armed = false;

    private bool $reading = false;

    /** @var array<string, true> warning codes already logged (a fixed, small set) */
    private array $warned = [];

    /** @var array<string, true> warning codes logged by the build in progress */
    private array $warnedNow = [];

    /**
     * @param list<string> $allowedOrigins `nowo_beacon.credentials_allowed_origins` (`scheme://host[:port]`); the origin of
     *                                     the configured DSN is always allowed
     */
    public function __construct(
        private readonly BeaconDsnParser $parser,
        #[SensitiveParameter]
        mixed $configDsn,
        #[SensitiveParameter]
        mixed $configWorkerKey = '',
        private readonly BeaconCredentialsProviderInterface|Closure|null $provider = null,
        private readonly int $cacheTtl = self::DEFAULT_CACHE_TTL,
        private readonly ?ClockInterface $clock = null,
        private readonly LoggerInterface|Closure|null $logger = null,
        private readonly array $allowedOrigins = [],
        private readonly ?DsnPolicyReporter $dsnPolicy = null,
    ) {
        $this->configDsn       = new SensitiveParameterValue(is_string($configDsn) ? trim($configDsn) : '');
        $this->configWorkerKey = new SensitiveParameterValue(is_string($configWorkerKey) ? trim($configWorkerKey) : '');
    }

    /**
     * Whether a credentials provider is configured.
     */
    public function hasProvider(): bool
    {
        return $this->provider !== null;
    }

    /**
     * Seconds a provider answer is reused.
     */
    public function cacheTtl(): int
    {
        return max(0, $this->cacheTtl);
    }

    /**
     * Allow provider reads from now on (called on the first request, console command or worker start).
     */
    public function arm(): void
    {
        if ($this->armed) {
            return;
        }

        // @igor-ignore - Process lifecycle flag (kernel booted), no request data.
        $this->armed = true;
        // @igor-ignore - Cache expiry timestamp, no request data.
        $this->expiresAt = 0.0;
    }

    /**
     * Effective credentials (cached for the TTL).
     *
     * @phpstan-impure
     */
    public function resolve(): ResolvedBeaconCredentials
    {
        if ($this->reading) {
            return $this->current ?? $this->build(null, false);
        }

        if ($this->current instanceof ResolvedBeaconCredentials && ($this->provider === null || !$this->armed || $this->seconds() < $this->expiresAt)) {
            return $this->current;
        }

        return $this->load();
    }

    /**
     * Re-read the provider now (at most once per {@see REFRESH_BACKOFF} seconds). Returns whether any effective value
     * changed.
     */
    public function refresh(): bool
    {
        if ($this->provider === null || !$this->armed || $this->reading) {
            return false;
        }

        $now = $this->seconds();
        if ($this->lastRefreshAt !== null && $now - $this->lastRefreshAt < self::REFRESH_BACKOFF) {
            return false;
        }

        // @igor-ignore - Backoff timestamp, no request data.
        $this->lastRefreshAt = $now;
        $before              = $this->current?->generation;

        return $this->load()->generation !== $before;
    }

    /**
     * Make the cache expire now (the next use re-reads the provider), e.g. after the stored credentials changed.
     */
    public function invalidate(): void
    {
        // @igor-ignore - Cache expiry timestamp, no request data.
        $this->expiresAt = 0.0;
    }

    /**
     * `kernel.reset`: same as {@see invalidate()}. Correctness never depends on it (the cache also expires by time).
     */
    public function reset(): void
    {
        $this->invalidate();
    }

    /**
     * Previous DSN while it is still valid.
     */
    public function previousDsn(): ?BeaconDsn
    {
        return $this->resolve()->previousDsn($this->now());
    }

    /**
     * Previous worker key while it is still valid.
     */
    public function previousWorkerKey(): ?WorkerKey
    {
        return $this->resolve()->previousWorkerKey($this->now());
    }

    /**
     * Current time (from the clock when one is set).
     */
    public function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['provider' => $this->provider instanceof BeaconCredentialsProviderInterface ? $this->provider::class : ($this->provider instanceof Closure ? 'lazy' : null), 'cache_ttl' => $this->cacheTtl, 'current' => $this->current];
    }

    /**
     * The provider, built on its first read when injected as a closure (1.25.2: the container never builds it together
     * with the Beacon client, which broke the client → resolver → provider → … → logger → Beacon handler cycle).
     *
     * @throws LogicException when the closure does not return a provider
     */
    private function provider(): BeaconCredentialsProviderInterface
    {
        if ($this->provider instanceof BeaconCredentialsProviderInterface) {
            return $this->provider;
        }

        if (!$this->builtProvider instanceof BeaconCredentialsProviderInterface) {
            $provider = $this->provider instanceof Closure ? ($this->provider)() : null;
            if (!$provider instanceof BeaconCredentialsProviderInterface) {
                throw new LogicException('The Beacon credentials provider closure must return a ' . BeaconCredentialsProviderInterface::class . '.');
            }

            // @igor-ignore - The provider service, built once (no request data).
            $this->builtProvider = $provider;
        }

        return $this->builtProvider;
    }

    /**
     * The logger, built on first use when injected as a closure (same cycle as {@see provider()}).
     */
    private function logger(): ?LoggerInterface
    {
        if (!$this->logger instanceof Closure) {
            return $this->logger;
        }

        $logger = ($this->logger)();

        return $logger instanceof LoggerInterface ? $logger : null;
    }

    private function load(): ResolvedBeaconCredentials
    {
        $record   = null;
        $consults = $this->provider !== null && $this->armed;
        if ($consults) {
            // @igor-ignore - Re-entrancy guard, set and cleared within this call.
            $this->reading = true;
            try {
                // Resolved here, inside the guard: building the provider (InstanceSettings, Doctrine, the logger and its
                // Beacon handler) may itself report through Beacon, which then gets the configuration.
                $record = $this->provider()->current();
                // @igor-ignore - Fixed set of warning codes, no request data.
                unset($this->warned['provider_failed']);
            } catch (Throwable $exception) {
                $this->warnOnce('provider_failed', 'Beacon credentials provider failed ({exception}); using the configured credentials.', ['exception' => $exception::class]);
            } finally {
                // @igor-ignore - Re-entrancy guard, set and cleared within this call.
                $this->reading = false;
            }
        }

        $snapshot = $this->build($record, true);
        if ($consults) {
            // 1.28.0: nowo_beacon.dsn_policy, once the provider is consulted (before that the configuration alone may
            // look empty while the provider has the DSN). The reporter writes once per process.
            $this->dsnPolicy?->report($this->dsnPolicy->policy()->checkFor(DsnCheck::SUBJECT_DSN, $snapshot->dsnState(), $snapshot->dsnProblem()));
        }

        // @igor-ignore - Process-wide credentials cache (configuration / provider values, no request data), expires by time.
        $this->current = $snapshot;
        // @igor-ignore - Cache expiry timestamp, no request data.
        $this->expiresAt = $this->seconds() + $this->cacheTtl();

        return $snapshot;
    }

    /**
     * Merge `$record` over the configuration. With `$track`, bumps the generation when any effective value changed.
     */
    private function build(?BeaconCredentials $record, bool $track): ResolvedBeaconCredentials
    {
        // @igor-ignore - Fixed set of warning codes, no request data.
        $this->warnedNow                                    = [];
        [$dsn, $dsnRaw, $dsnProblem, $dsnSource, $dsnState] = $this->resolveDsn($record?->dsn());
        [$key, $keyRaw, $keyProblem, $keySource, $keyState] = $this->resolveWorkerKey($record?->workerKey());

        // Audit NS-M1: the configured worker key never follows a provider DSN to another origin.
        if ($keySource === ResolvedBeaconCredentials::SOURCE_CONFIG && !$this->configuredSecretsMayGoTo($dsn, $dsnSource)) {
            $this->warnOnce('config_worker_key_other_origin', 'The configured Beacon worker key is not used with the DSN of the credentials provider, which targets another origin than nowo_beacon.dsn: remote Messenger commands are off until the provider also stores the worker key.');
            [$key, $keyRaw, $keyProblem, $keySource, $keyState] = [null, null, 'The configured worker key is not sent to the DSN of the credentials provider (another origin than nowo_beacon.dsn): store the worker key with the DSN.', ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::INVALID];
        }

        $previousDsn       = $this->previousDsnOf($record, $dsn);
        $previousWorkerKey = $this->previousWorkerKeyOf($record, $dsn, $dsnSource);

        $effective = new BeaconCredentials(
            $dsnRaw,
            $keyRaw,
            $previousDsn instanceof BeaconDsn ? $record?->previousDsn() : null,
            $previousDsn instanceof BeaconDsn ? $record?->previousDsnExpiresAt() : null,
            $previousWorkerKey instanceof WorkerKey ? $record?->previousWorkerKey() : null,
            $previousWorkerKey instanceof WorkerKey ? $record?->previousWorkerKeyExpiresAt() : null,
        );

        $generation = $track ? $this->track($effective) : $this->generation;

        return new ResolvedBeaconCredentials($generation, $effective, $dsn, $dsnProblem, $dsnSource, $key, $keyProblem, $keySource, $previousDsn, $previousWorkerKey, $dsnState, $keyState);
    }

    /**
     * @return array{0: ?BeaconDsn, 1: ?string, 2: ?string, 3: string, 4: string} value, raw, problem, source, state
     */
    private function resolveDsn(#[SensitiveParameter] ?string $fromProvider): array
    {
        $refused = null;
        if ($fromProvider !== null) {
            try {
                $parsed = $this->parser->parse($fromProvider);
                if ($this->isOriginAllowed($parsed->getOrigin())) {
                    return [$parsed, $fromProvider, null, ResolvedBeaconCredentials::SOURCE_PROVIDER, DsnCheck::OK];
                }

                $refused = 'The Beacon DSN of the credentials provider targets an origin that is not in nowo_beacon.credentials_allowed_origins.';
                $this->warnOnce('provider_dsn_origin_not_allowed', 'The Beacon DSN of the credentials provider targets {origin}, which is not in nowo_beacon.credentials_allowed_origins; using the configured DSN.', ['origin' => $parsed->getOrigin()]);
            } catch (InvalidBeaconDsnException $e) {
                $reason  = DsnPolicy::safeReason($e->getMessage(), $fromProvider);
                $refused = 'Invalid Beacon DSN from the credentials provider: ' . $reason;
                $this->warnOnce('provider_dsn_invalid', 'The Beacon DSN of the credentials provider is invalid ({reason}); using the configured DSN.', ['reason' => $reason]);
            }
        }

        $configured = (string) $this->configDsn->getValue();
        if ($configured === '') {
            return $refused !== null
                ? [null, null, $refused, ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::INVALID]
                : [null, null, 'No Beacon DSN: nowo_beacon.dsn (BEACON_DSN) is empty and the credentials provider has none.', ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::MISSING];
        }

        try {
            return [$this->parser->parse($configured), $configured, null, ResolvedBeaconCredentials::SOURCE_CONFIG, DsnCheck::OK];
        } catch (InvalidBeaconDsnException $e) {
            return [null, null, 'Invalid Beacon DSN: ' . DsnPolicy::safeReason($e->getMessage(), $configured), ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::INVALID];
        }
    }

    /**
     * @return array{0: ?WorkerKey, 1: ?string, 2: ?string, 3: string, 4: string} value, raw, problem, source, state
     */
    private function resolveWorkerKey(#[SensitiveParameter] ?string $fromProvider): array
    {
        $refused = false;
        if ($fromProvider !== null) {
            if (WorkerKey::isValid($fromProvider)) {
                return [new WorkerKey($fromProvider), $fromProvider, null, ResolvedBeaconCredentials::SOURCE_PROVIDER, DsnCheck::OK];
            }

            $refused = true;
            $this->warnOnce('provider_worker_key_invalid', 'The Beacon worker key of the credentials provider is not a "bwk_…" key; using the configured worker key.');
        }

        $configured = (string) $this->configWorkerKey->getValue();
        if ($configured === '') {
            return $refused
                ? [null, null, 'Invalid Beacon worker key from the credentials provider: ' . DsnCheck::INVALID_WORKER_KEY_REASON . '.', ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::INVALID]
                : [null, null, 'nowo_beacon.messenger.remote_retry.worker_key is empty (set BEACON_WORKER_KEY) and the credentials provider has none.', ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::MISSING];
        }

        if (!WorkerKey::isValid($configured)) {
            return [null, null, 'Invalid Beacon worker key: ' . DsnCheck::INVALID_WORKER_KEY_REASON . '.', ResolvedBeaconCredentials::SOURCE_NONE, DsnCheck::INVALID];
        }

        return [new WorkerKey($configured), $configured, null, ResolvedBeaconCredentials::SOURCE_CONFIG, DsnCheck::OK];
    }

    /**
     * The previous DSN, when it has an expiry, parses and targets the same origin and project as the current one.
     */
    private function previousDsnOf(?BeaconCredentials $record, ?BeaconDsn $current): ?BeaconDsn
    {
        $raw = $record?->previousDsn();
        if ($raw === null) {
            return null;
        }

        if (!$record?->previousDsnExpiresAt() instanceof DateTimeImmutable) {
            $this->warnOnce('previous_dsn_no_expiry', 'The previous Beacon DSN has no expiry: it is ignored.');

            return null;
        }

        if ($this->expiresTooLate($record->previousDsnExpiresAt())) {
            $this->warnOnce('previous_dsn_expiry_too_late', 'The previous Beacon DSN expires more than 30 days from now: it is ignored.');

            return null;
        }

        try {
            $previous = $this->parser->parse($raw);
        } catch (InvalidBeaconDsnException $e) {
            $this->warnOnce('previous_dsn_invalid', 'The previous Beacon DSN is invalid ({reason}): it is ignored.', ['reason' => DsnPolicy::safeReason($e->getMessage(), $raw)]);

            return null;
        }

        // Same origin as the current DSN, itself allowed (credentials_allowed_origins or the configured DSN).
        if (!$current instanceof BeaconDsn || $previous->getOrigin() !== $current->getOrigin() || $previous->getProjectId() !== $current->getProjectId()) {
            $this->warnOnce('previous_dsn_other_target', 'The previous Beacon DSN targets another Beacon origin or project than the current one: it is ignored.');

            return null;
        }

        return $previous;
    }

    private function previousWorkerKeyOf(?BeaconCredentials $record, ?BeaconDsn $dsn, string $dsnSource): ?WorkerKey
    {
        $raw = $record?->previousWorkerKey();
        if ($raw === null) {
            return null;
        }

        // A previous key may be a former configured key copied by the rotate command: same origin rule (audit NS-M1).
        if ($dsnSource === ResolvedBeaconCredentials::SOURCE_PROVIDER && $this->configOrigin() !== null && !$this->configuredSecretsMayGoTo($dsn, $dsnSource)) {
            $this->warnOnce('previous_worker_key_other_origin', 'The previous Beacon worker key is not used with a provider DSN that targets another origin than nowo_beacon.dsn: it is ignored.');

            return null;
        }

        if (!$record?->previousWorkerKeyExpiresAt() instanceof DateTimeImmutable) {
            $this->warnOnce('previous_worker_key_no_expiry', 'The previous Beacon worker key has no expiry: it is ignored.');

            return null;
        }

        if ($this->expiresTooLate($record->previousWorkerKeyExpiresAt())) {
            $this->warnOnce('previous_worker_key_expiry_too_late', 'The previous Beacon worker key expires more than 30 days from now: it is ignored.');

            return null;
        }

        if (!WorkerKey::isValid($raw)) {
            $this->warnOnce('previous_worker_key_invalid', 'The previous Beacon worker key is not a "bwk_…" key: it is ignored.');

            return null;
        }

        return new WorkerKey($raw);
    }

    private function expiresTooLate(?DateTimeImmutable $expiresAt): bool
    {
        return $expiresAt instanceof DateTimeImmutable && $expiresAt->getTimestamp() > $this->now()->getTimestamp() + self::MAX_PREVIOUS_LIFETIME;
    }

    /**
     * Whether a provider DSN may target `$origin` (`scheme://host[:port]`, compared exactly): an origin listed in
     * `credentials_allowed_origins` or the configured DSN's origin (owner decision 2026-11-12, 1.25.1). With neither,
     * every provider DSN is refused.
     */
    public function isOriginAllowed(string $origin): bool
    {
        return in_array($origin, $this->allowedOrigins, true) || $origin === $this->configOrigin();
    }

    /**
     * Origin (scheme, host, port) of the configured DSN, or null when it is empty or invalid.
     */
    private function configOrigin(): ?string
    {
        $configured = (string) $this->configDsn->getValue();
        if ($configured === '') {
            return null;
        }

        try {
            return $this->parser->parse($configured)->getOrigin();
        } catch (InvalidBeaconDsnException) {
            return null;
        }
    }

    /**
     * Whether secrets that come from the configuration (or were copied from it) may be sent to `$dsn`: always for a
     * configured DSN; for a provider DSN only when it has the configured DSN's origin (audit NS-M1: a database writer
     * can redirect events, never obtain the configured worker key).
     */
    private function configuredSecretsMayGoTo(?BeaconDsn $dsn, string $dsnSource): bool
    {
        if ($dsnSource !== ResolvedBeaconCredentials::SOURCE_PROVIDER) {
            return true;
        }

        $origin = $this->configOrigin();

        return $origin !== null && $dsn instanceof BeaconDsn && $dsn->getOrigin() === $origin;
    }

    /**
     * Bump the generation when the effective values differ from the last tracked ones.
     */
    private function track(BeaconCredentials $effective): int
    {
        $fingerprint = implode("\0", [
            $effective->dsn() ?? '',
            $effective->workerKey() ?? '',
            $effective->previousDsn() ?? '',
            $effective->previousDsnExpiresAt()?->format('U') ?? '',
            $effective->previousWorkerKey() ?? '',
            $effective->previousWorkerKeyExpiresAt()?->format('U') ?? '',
        ]);

        $known = $this->fingerprint?->getValue();
        if (is_string($known) && hash_equals($known, $fingerprint)) {
            return $this->generation;
        }

        // @igor-ignore - Process-wide credentials version (configuration / provider values, no request data).
        $this->fingerprint = new SensitiveParameterValue($fingerprint);
        // @igor-ignore - Process-wide credentials version.
        ++$this->generation;
        // Values that change later may deserve their own warnings; the ones logged for these values, and a provider
        // failure streak, keep their single warning.
        $kept = $this->warnedNow;
        if (isset($this->warned['provider_failed'])) {
            $kept['provider_failed'] = true;
        }

        // @igor-ignore - Fixed set of warning codes, no request data.
        $this->warned = $kept;

        return $this->generation;
    }

    /**
     * @param array<string, scalar> $context
     */
    private function warnOnce(string $code, string $message, array $context = []): void
    {
        if (isset($this->warned[$code])) {
            return;
        }

        // @igor-ignore - Fixed set of warning codes, no request data.
        $this->warned[$code] = true;
        // @igor-ignore - Fixed set of warning codes, no request data.
        $this->warnedNow[$code] = true;
        $this->logger()?->warning($message, [...$context, EnvelopeTransport::LOG_CONTEXT_FLAG => true]);
    }

    private function seconds(): float
    {
        if (!$this->clock instanceof ClockInterface) {
            return microtime(true);
        }

        return (float) $this->clock->now()->format('U.u');
    }
}
