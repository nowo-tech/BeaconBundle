<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Messenger\RemoteRetry;

use InvalidArgumentException;
use LogicException;
use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\DsnCheck;
use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyReporter;
use Nowo\BeaconBundle\Dsn\InvalidBeaconDsnException;
use SensitiveParameter;
use SensitiveParameterValue;

use function is_string;
use function preg_match;
use function strcasecmp;
use function trim;

/**
 * Beacon DSN + worker key of `messenger.remote_retry`, resolved lazily at runtime (both usually come
 * from env vars, so an empty or malformed value disables the feature with one explanation instead
 * of failing container compilation).
 *
 * The resolved value depends only on the process environment, so it is computed once per process. The raw values
 * are held in {@see SensitiveParameterValue}s (hidden from dumps and traces) and the object cannot be serialized.
 *
 * With a {@see BeaconCredentialsResolver} (1.25, `nowo_beacon.credentials_provider` set), every call reads the effective
 * credentials from it instead (provider record over configuration, cached for the TTL), the previous worker key stays
 * accepted until its expiry and {@see refresh()} re-reads them after an HTTP 401.
 */
final class RemoteRetryCredentials
{
    private const UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private bool $resolved = false;

    private ?BeaconDsn $dsn = null;

    private ?WorkerKey $workerKey = null;

    private ?string $problem = null;

    private readonly SensitiveParameterValue $rawDsn;

    private readonly SensitiveParameterValue $rawWorkerKey;

    public function __construct(
        private readonly BeaconDsnParser $parser,
        #[SensitiveParameter]
        mixed $rawDsn,
        #[SensitiveParameter]
        mixed $rawWorkerKey,
        private readonly ?BeaconCredentialsResolver $resolver = null,
        private readonly ?DsnPolicyReporter $dsnPolicy = null,
    ) {
        $this->rawDsn       = new SensitiveParameterValue($rawDsn);
        $this->rawWorkerKey = new SensitiveParameterValue($rawWorkerKey);
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['dsn' => $this->dsn, 'worker_key' => $this->workerKey, 'problem' => $this->problem];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('Beacon remote-retry credentials cannot be serialized.');
    }

    /**
     * Why remote commands cannot run (null when DSN and worker key are usable).
     *
     * 1.28.0: a missing or invalid worker key is also reported per `nowo_beacon.dsn_policy` (once per process, the
     * reason only); the DSN is reported by the Beacon client.
     */
    public function problem(): ?string
    {
        if ($this->resolver instanceof BeaconCredentialsResolver) {
            $resolved = $this->resolver->resolve();
            $this->dsnPolicy?->report($this->dsnPolicy->policy()->checkFor(DsnCheck::SUBJECT_WORKER_KEY, $resolved->workerKeyState(), $resolved->workerKeyProblem()));

            return $resolved->dsnProblem() ?? $resolved->workerKeyProblem();
        }

        $this->resolve();
        $this->dsnPolicy?->report($this->dsnPolicy->policy()->workerKeyCheck($this->rawWorkerKey->getValue()));

        return $this->problem;
    }

    /**
     * 1.28.0: whether `nowo_beacon.dsn_policy` reports the problems of {@see problem()} (then nobody else should).
     */
    public function hasDsnPolicy(): bool
    {
        return $this->dsnPolicy instanceof DsnPolicyReporter;
    }

    /**
     * Follows the credentials provider when one is configured.
     *
     * @phpstan-impure
     */
    public function dsn(): ?BeaconDsn
    {
        if ($this->resolver instanceof BeaconCredentialsResolver) {
            return $this->resolver->resolve()->dsn();
        }

        $this->resolve();

        return $this->dsn;
    }

    /**
     * Follows the credentials provider when one is configured.
     *
     * @phpstan-impure
     */
    public function workerKey(): ?WorkerKey
    {
        if ($this->resolver instanceof BeaconCredentialsResolver) {
            $resolved = $this->resolver->resolve();

            return $resolved->dsn() instanceof BeaconDsn ? $resolved->workerKey() : null;
        }

        $this->resolve();

        return $this->workerKey;
    }

    /**
     * Worker key replaced by the last rotation, while it has not expired (only with a credentials provider).
     */
    public function previousWorkerKey(): ?WorkerKey
    {
        return $this->resolver?->previousWorkerKey();
    }

    /**
     * Re-read the credentials now (with backoff); whether they changed. Always false without a credentials provider.
     */
    public function refresh(): bool
    {
        return $this->resolver?->refresh() ?? false;
    }

    /**
     * Whether a command's `project` belongs to the DSN project.
     *
     * With a UUID DSN the values must match (case-insensitive). With a legacy numeric DSN id the
     * client cannot know the project UUID; the per-project signing key already binds the command
     * to this project, so the check passes.
     */
    public function matchesProject(string $project): bool
    {
        $dsn = $this->dsn();
        if (!$dsn instanceof BeaconDsn) {
            return false;
        }

        $own = $dsn->getProjectId();
        if (preg_match(self::UUID_PATTERN, $own) !== 1) {
            return $project !== '';
        }

        return strcasecmp($own, $project) === 0;
    }

    private function resolve(): void
    {
        if ($this->resolved) {
            return;
        }

        // @igor-ignore - Derived once per process from immutable configuration / env (no request data).
        $this->resolved = true;

        $rawDsn = $this->rawDsn->getValue();
        $dsn    = is_string($rawDsn) ? trim($rawDsn) : '';
        if ($dsn === '') {
            // @igor-ignore - Derived once per process from immutable configuration / env.
            $this->problem = 'BEACON_DSN is empty: remote Messenger commands need the Beacon DSN.';

            return;
        }

        try {
            // @igor-ignore - Derived once per process from immutable configuration / env.
            $this->dsn = $this->parser->parse($dsn);
        } catch (InvalidBeaconDsnException $e) {
            // @igor-ignore - Derived once per process from immutable configuration / env.
            $this->problem = 'Invalid Beacon DSN: ' . DsnPolicy::safeReason($e->getMessage(), $dsn);

            return;
        }

        $rawKey = $this->rawWorkerKey->getValue();
        $key    = is_string($rawKey) ? trim($rawKey) : '';
        if ($key === '') {
            // @igor-ignore - Derived once per process from immutable configuration / env.
            $this->problem = 'nowo_beacon.messenger.remote_retry.worker_key is empty (set BEACON_WORKER_KEY).';

            return;
        }

        try {
            // @igor-ignore - Derived once per process from immutable configuration / env.
            $this->workerKey = new WorkerKey($key);
        } catch (InvalidArgumentException $e) {
            // @igor-ignore - Derived once per process from immutable configuration / env.
            $this->problem = $e->getMessage();
        }
    }
}
