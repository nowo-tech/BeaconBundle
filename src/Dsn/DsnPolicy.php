<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Dsn;

use InvalidArgumentException;
use Nowo\BeaconBundle\Messenger\RemoteRetry\WorkerKey;
use SensitiveParameter;

use function in_array;
use function is_string;
use function preg_replace;
use function preg_split;
use function sprintf;
use function str_contains;
use function strlen;
use function strtolower;
use function trim;

/**
 * `nowo_beacon.dsn_policy` (1.28.0): what happens when the Beacon DSN (`BEACON_DSN`) or the worker key of remote
 * Messenger commands (`BEACON_WORKER_KEY`) is missing or malformed at runtime.
 *
 * - `ignore`: Beacon stays off for that value, silently.
 * - `warn`: the same, plus one warning per process on `error_log()` / stderr ({@see DsnPolicyReporter}).
 * - `fail`: the same as `warn` at error level; `nowo:beacon:test --check-only` exits non-zero (the deploy gate). It never
 *   aborts the kernel or a request, and the non-critical HealthKit `beacon_dsn` probe reports `degraded`, never `error`
 *   (`warn` too), so the instance is never taken out of traffic.
 *
 * Env-only setting (REQ-RUNTIME-004: wiring / security): it is never read from the database. Immutable.
 */
final class DsnPolicy
{
    public const IGNORE = 'ignore';

    public const WARN = 'warn';

    public const FAIL = 'fail';

    /** @var list<string> */
    public const ACTIONS = [self::IGNORE, self::WARN, self::FAIL];

    public const DEFAULT_ON_MISSING = self::IGNORE;

    public const DEFAULT_ON_INVALID = self::WARN;

    /**
     * @throws InvalidArgumentException when an action is not ignore, warn or fail
     */
    public function __construct(
        public readonly string $onMissing = self::DEFAULT_ON_MISSING,
        public readonly string $onInvalid = self::DEFAULT_ON_INVALID,
    ) {
        foreach (['on_missing' => $onMissing, 'on_invalid' => $onInvalid] as $key => $action) {
            if (!in_array($action, self::ACTIONS, true)) {
                throw new InvalidArgumentException(sprintf('Invalid nowo_beacon.dsn_policy.%s "%s" (allowed: ignore, warn, fail).', $key, $action));
            }
        }
    }

    /**
     * Action for a state: {@see DsnCheck::MISSING} → `on_missing`, {@see DsnCheck::INVALID} → `on_invalid`, anything
     * else (a usable value) → `ignore`.
     */
    public function actionFor(string $state): string
    {
        return match ($state) {
            DsnCheck::MISSING => $this->onMissing,
            DsnCheck::INVALID => $this->onInvalid,
            default           => self::IGNORE,
        };
    }

    /**
     * Check of a state already classified elsewhere (the credentials resolver), with its policy action.
     */
    public function checkFor(string $subject, string $state, ?string $reason = null): DsnCheck
    {
        return new DsnCheck($subject, $state, $this->actionFor($state), $state === DsnCheck::OK ? null : $reason);
    }

    /**
     * Classify a raw DSN value: empty (after trim) = missing, refused by the parser = invalid. The reason never
     * contains the value ({@see safeReason()}).
     */
    public function dsnCheck(#[SensitiveParameter] mixed $raw, BeaconDsnParser $parser): DsnCheck
    {
        $value = is_string($raw) ? trim($raw) : '';
        if ($value === '') {
            return $this->checkFor(DsnCheck::SUBJECT_DSN, DsnCheck::MISSING, 'BEACON_DSN (nowo_beacon.dsn) is empty');
        }

        try {
            $parser->parse($value);
        } catch (InvalidBeaconDsnException $e) {
            return $this->checkFor(DsnCheck::SUBJECT_DSN, DsnCheck::INVALID, self::safeReason($e->getMessage(), $value));
        }

        return $this->checkFor(DsnCheck::SUBJECT_DSN, DsnCheck::OK);
    }

    /**
     * Classify a raw worker key: empty (after trim) = missing, not a `bwk_…` key ({@see WorkerKey::isValid()}) = invalid.
     */
    public function workerKeyCheck(#[SensitiveParameter] mixed $raw): DsnCheck
    {
        $value = is_string($raw) ? trim($raw) : '';
        if ($value === '') {
            return $this->checkFor(DsnCheck::SUBJECT_WORKER_KEY, DsnCheck::MISSING, 'BEACON_WORKER_KEY (nowo_beacon.messenger.remote_retry.worker_key) is empty');
        }

        if (!WorkerKey::isValid($value)) {
            return $this->checkFor(DsnCheck::SUBJECT_WORKER_KEY, DsnCheck::INVALID, DsnCheck::INVALID_WORKER_KEY_REASON);
        }

        return $this->checkFor(DsnCheck::SUBJECT_WORKER_KEY, DsnCheck::OK);
    }

    /**
     * A parser message without any part of the raw value: quoted fragments (the core parser quotes what it echoes,
     * e.g. the scheme) become `"***"`, and a message that still contains a piece of the value (4+ characters between
     * DSN separators, `http` / `https` excepted) is replaced by the generic format hint.
     */
    public static function safeReason(string $message, #[SensitiveParameter] string $raw): string
    {
        $reason = (string) preg_replace('/"[^"]*"/', '"***"', $message);
        foreach (preg_split('#[:/@?\#\s]+#', $raw) ?: [] as $piece) {
            if (strlen($piece) >= 4 && !in_array(strtolower($piece), ['http', 'https'], true) && str_contains($reason, $piece)) {
                return DsnCheck::GENERIC_DSN_REASON;
            }
        }

        return $reason;
    }
}
