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
 * - `degraded`: a problem whose policy is `warn`;
 * - `error` (down): a problem whose policy is `fail`.
 *
 * The message carries the reasons, the data only the states (`dsn` / `worker_key` → ok | missing | invalid): never a
 * value. No I/O, so the timeout is not used. Stateless.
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
        $warnings = [];
        $failures = [];
        foreach ($this->checker->checks() as $check) {
            $data[$check->subject] = $check->state;
            if ($check->fails()) {
                $failures[] = $check->describe();
            } elseif ($check->isProblem() && $check->action === DsnPolicy::WARN) {
                $warnings[] = $check->describe();
            }
        }

        if ($failures !== []) {
            return ProbeResult::error(implode(' ', [...$failures, ...$warnings]), $data);
        }

        if ($warnings !== []) {
            return ProbeResult::degraded(implode(' ', $warnings), $data);
        }

        return ProbeResult::ok($data, $this->checker->isEnabled() ? null : 'Beacon is disabled (nowo_beacon.enabled: false).');
    }
}
