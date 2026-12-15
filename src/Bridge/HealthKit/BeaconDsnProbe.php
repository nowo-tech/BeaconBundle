<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Bridge\HealthKit;

use Nowo\BeaconBundle\Dsn\DsnPolicy;
use Nowo\BeaconBundle\Dsn\DsnPolicyChecker;
use Nowo\HealthKitBundle\Probe\HealthProbeInterface;
use Nowo\HealthKitBundle\Probe\ProbeResult;

use function implode;

/**
 * HealthKit probe `beacon_dsn` (1.28.0), registered only when nowo-tech/health-kit-bundle is installed.
 *
 * Applies `nowo_beacon.dsn_policy` to the Beacon DSN and, with remote Messenger commands enabled, the worker key:
 * - `ok`: every value is valid, or missing / invalid with the policy `ignore` (also when `nowo_beacon.enabled` is false);
 * - `degraded`: a problem whose policy is `warn` or `fail`.
 *
 * Never `error` (owner decision 2026-12-15): a monitoring misconfiguration must never take the instance out of traffic,
 * so the probe is also registered non-critical. The deploy gate for `fail` is `nowo:beacon:test --check-only` (exit 1).
 * The data tells `warn` from `fail`: `dsn` / `worker_key` → ok | missing | invalid, `dsn_action` / `worker_key_action` →
 * ignore | warn | fail; the message carries the reasons, never a value. No I/O, so the timeout is not used. Stateless.
 */
final class BeaconDsnProbe implements HealthProbeInterface
{
    public const NAME = 'beacon_dsn';

    public function __construct(
        private readonly DsnPolicyChecker $checker,
    ) {
    }

    public function check(float $timeout): ProbeResult
    {
        $data     = [];
        $problems = [];
        foreach ($this->checker->checks() as $check) {
            $data[$check->subject]             = $check->state;
            $data[$check->subject . '_action'] = $check->isProblem() ? $check->action : DsnPolicy::IGNORE;
            if ($check->isReported()) {
                $problems[] = $check->describe();
            }
        }

        if ($problems !== []) {
            return ProbeResult::degraded(implode(' ', $problems), $data);
        }

        return ProbeResult::ok($data, $this->checker->isEnabled() ? null : 'Beacon is disabled (nowo_beacon.enabled: false).');
    }
}
