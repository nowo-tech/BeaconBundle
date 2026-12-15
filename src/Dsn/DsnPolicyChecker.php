<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Dsn;

use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use SensitiveParameter;
use SensitiveParameterValue;

/**
 * Evaluates `nowo_beacon.dsn_policy` (1.28.0) on demand, for `nowo:beacon:test --check-only` and the HealthKit
 * `beacon_dsn` probe: the Beacon DSN and, when `messenger.remote_retry.enabled`, the worker key.
 *
 * With a credentials provider the effective values are checked (provider record over configuration); otherwise the
 * configured (env-resolved) values. Stateless: every call evaluates again. The raw values are held in
 * {@see SensitiveParameterValue}s and never leave this class; only {@see DsnCheck}s (redacted reasons) do.
 */
final class DsnPolicyChecker
{
    private readonly SensitiveParameterValue $dsn;

    private readonly SensitiveParameterValue $workerKey;

    public function __construct(
        private readonly DsnPolicy $policy,
        private readonly BeaconDsnParser $parser,
        private readonly bool $enabled,
        #[SensitiveParameter]
        mixed $dsn,
        private readonly bool $remoteRetry = false,
        #[SensitiveParameter]
        mixed $workerKey = '',
        private readonly ?BeaconCredentialsResolver $credentials = null,
    ) {
        $this->dsn       = new SensitiveParameterValue($dsn);
        $this->workerKey = new SensitiveParameterValue($workerKey);
    }

    /**
     * Whether `nowo_beacon.enabled` is true (with false, nothing is checked).
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * The DSN check, then the worker key check when remote Messenger commands are enabled. Empty when Beacon is
     * disabled.
     *
     * @return list<DsnCheck>
     */
    public function checks(): array
    {
        if (!$this->enabled) {
            return [];
        }

        if ($this->credentials?->hasProvider() === true) {
            $resolved = $this->credentials->resolve();
            $checks   = [$this->policy->checkFor(DsnCheck::SUBJECT_DSN, $resolved->dsnState(), $resolved->dsnProblem())];
            if ($this->remoteRetry) {
                $checks[] = $this->policy->checkFor(DsnCheck::SUBJECT_WORKER_KEY, $resolved->workerKeyState(), $resolved->workerKeyProblem());
            }

            return $checks;
        }

        $checks = [$this->policy->dsnCheck($this->dsn->getValue(), $this->parser)];
        if ($this->remoteRetry) {
            $checks[] = $this->policy->workerKeyCheck($this->workerKey->getValue());
        }

        return $checks;
    }

    /**
     * Whether any check fails under the policy (`fail`).
     */
    public function fails(): bool
    {
        foreach ($this->checks() as $check) {
            if ($check->fails()) {
                return true;
            }
        }

        return false;
    }
}
