<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Dsn;

/**
 * Outcome of one `nowo_beacon.dsn_policy` check (1.28.0): which value (DSN or worker key), its state, the policy action
 * and a reason. It never holds the value itself, only a redacted explanation, so it is safe to print and log.
 */
final class DsnCheck
{
    public const SUBJECT_DSN = 'dsn';

    public const SUBJECT_WORKER_KEY = 'worker_key';

    public const OK = 'ok';

    public const MISSING = 'missing';

    public const INVALID = 'invalid';

    public const GENERIC_DSN_REASON = 'Invalid DSN. Expected format: https://PUBLIC_KEY:SECRET_KEY@host:port/PROJECT_ID';

    public const INVALID_WORKER_KEY_REASON = 'expected "bwk_" followed by base64url characters';

    public function __construct(
        public readonly string $subject,
        public readonly string $state,
        public readonly string $action,
        public readonly ?string $reason = null,
    ) {
    }

    /**
     * Whether the value is missing or invalid (whatever the action).
     */
    public function isProblem(): bool
    {
        return $this->state !== self::OK;
    }

    /**
     * Whether the policy reports this problem (`warn` or `fail`).
     */
    public function isReported(): bool
    {
        return $this->isProblem() && $this->action !== DsnPolicy::IGNORE;
    }

    /**
     * Whether the policy is `fail` for this problem (deploy gate, HealthKit error).
     */
    public function fails(): bool
    {
        return $this->isProblem() && $this->action === DsnPolicy::FAIL;
    }

    /**
     * Human name of the checked value (never the value).
     */
    public function label(): string
    {
        return $this->subject === self::SUBJECT_WORKER_KEY
            ? 'Beacon worker key (BEACON_WORKER_KEY)'
            : 'Beacon DSN (BEACON_DSN)';
    }

    /**
     * What Beacon does without the value.
     */
    public function consequence(): string
    {
        return $this->subject === self::SUBJECT_WORKER_KEY
            ? 'remote Messenger commands are not polled'
            : 'Beacon reporting is off (null client)';
    }

    /**
     * One line for logs and console output, e.g. `Beacon DSN (BEACON_DSN) is invalid (…): Beacon reporting is off
     * (null client). nowo_beacon.dsn_policy.on_invalid: warn.`.
     */
    public function describe(): string
    {
        if (!$this->isProblem()) {
            return $this->label() . ' is valid.';
        }

        return $this->label() . ' is ' . $this->state
            . ($this->reason !== null && $this->reason !== '' ? ' (' . $this->reason . ')' : '')
            . ': ' . $this->consequence() . '. nowo_beacon.dsn_policy.on_' . $this->state . ': ' . $this->action . '.';
    }
}
