<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use Closure;
use LogicException;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Metrics\MetricsDsnSource;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Throwable;

use function count_chars;
use function gmdate;
use function hash_equals;
use function hash_hmac;
use function is_string;
use function microtime;
use function strlen;
use function substr;

/**
 * The usage key (`nowo_beacon.usage.key`, an environment variable) and the one place where a user identifier is used:
 * {@see token()} returns HMAC-SHA-256(token key, identifier) and nothing keeps the identifier.
 *
 * The token key is derived inside the bundle (1.30, audit ZOP-L2), so the payload contract does not change:
 * - per Beacon project: `HMAC-SHA-256(usage key, "beacon-usage/v1/" . projectId)`, so one key reused by several
 *   applications or projects never links a person across them;
 * - with `token_period: month` (the default) also per UTC calendar month:
 *   `HMAC-SHA-256(usage key, "beacon-usage/v1/" . projectId . "/" . "YYYY-MM")`, so a person's tokens change every
 *   month. Hour counts and UTC day and month counts stay exact (Beacon merges the hourly sketches inside one UTC
 *   month); local days or months across the UTC change of month count people twice; a distinct count across months is
 *   no longer possible.
 *
 * The key is checked once per process: missing, shorter than {@see MIN_LENGTH} bytes, with fewer than
 * {@see MIN_DISTINCT_BYTES} distinct bytes, or equal to the framework secret (`kernel.secret`) means "count nobody",
 * and one warning per process says why (never the key). It never falls back to another secret. The key and the derived
 * key are held in {@see SensitiveParameterValue}s: dumps and traces never show them, and the object cannot be
 * serialized.
 *
 * @internal
 */
final class UsageKey
{
    /** Shortest key accepted, in bytes (32 random bytes, e.g. `openssl rand -base64 32`). */
    public const MIN_LENGTH = 32;

    /** A key with fewer distinct bytes than this is a placeholder, not a random key. */
    public const MIN_DISTINCT_BYTES = 16;

    public const PERIOD_MONTH = 'month';

    public const PERIOD_NONE = 'none';

    public const LOW_ENTROPY = 'the usage key is not random (fewer than 16 distinct bytes); use e.g. openssl rand -base64 32';

    public const MISSING = 'the usage key is not set (nowo_beacon.usage.key, e.g. %env(BEACON_USAGE_KEY)%)';

    public const TOO_SHORT = 'the usage key is shorter than 32 bytes';

    public const FRAMEWORK_SECRET = 'the usage key is the framework secret (kernel.secret); use a dedicated key';

    private readonly SensitiveParameterValue $key;

    private ?string $problem = null;

    private bool $checked = false;

    /** Context (project and period) of the cached token key. */
    private string $context = '';

    private SensitiveParameterValue $tokenKey;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param MetricsDsnSource|null $dsnSource the Beacon project the token key is derived for (null: tests only)
     * @param string $period {@see PERIOD_MONTH} or {@see PERIOD_NONE}
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     */
    public function __construct(
        #[SensitiveParameter]
        ?string $key,
        private readonly ?ContainerBagInterface $parameters = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?MetricsDsnSource $dsnSource = null,
        private readonly string $period = self::PERIOD_MONTH,
        ?Closure $now = null,
    ) {
        $this->key      = new SensitiveParameterValue($key ?? '');
        $this->tokenKey = new SensitiveParameterValue('');
        $this->now      = $now ?? static fn (): float => microtime(true);
    }

    /**
     * Raw 32-byte token of a user identifier, or null when no valid key is configured, there is no Beacon project or
     * the identifier is empty.
     */
    public function token(#[SensitiveParameter] string $identifier): ?string
    {
        $key = $identifier === '' ? null : $this->tokenKey();

        return $key === null ? null : hash_hmac('sha256', $identifier, $key, true);
    }

    /**
     * Name of the shared store (1.30, classic processes): a 16-hex-digit HMAC of a fixed text under the per-project key,
     * so the key cannot be derived from it; `counts` without a usable key. A rotated key or another project gets a new
     * store and the old one is emptied; a new month keeps the store.
     */
    public function spoolNamespace(): string
    {
        $project = $this->problem() === null ? $this->project() : null;
        if ($project === null) {
            return 'counts';
        }

        /** @var string $key */
        $key = $this->key->getValue();

        // Per key and project only, never per period (audit ZOQ-L2): every entry carries its own month's tokens, so a
        // change of month keeps the store and nothing pending is lost.
        return 'k' . substr(hash_hmac('sha256', 'nowo-beacon-usage-spool', hash_hmac('sha256', 'beacon-usage/v1/' . $project, $key, true)), 0, 16);
    }

    /**
     * Why people are not counted (a fixed text, never the key), or null when the key is usable.
     */
    public function problem(): ?string
    {
        if ($this->checked) {
            return $this->problem;
        }

        // @igor-ignore - Checked once per process from configuration (a service constant), no request data.
        $this->checked = true;
        // @igor-ignore - Checked once per process from configuration (a service constant), no request data.
        $this->problem = $this->check();
        if ($this->problem !== null) {
            $this->logger?->warning('Beacon usage: people are not counted.', ['reason' => $this->problem]);
        }

        return $this->problem;
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['key' => '***'];
    }

    /**
     * @return array<never>
     */
    public function __serialize(): array
    {
        throw new LogicException('The Beacon usage key cannot be serialized.');
    }

    /**
     * The token key of the current project and period, derived once per context; null when people are not counted.
     */
    private function tokenKey(): ?string
    {
        if ($this->problem() !== null) {
            return null;
        }

        $project = $this->project();
        if ($project === null) {
            return null;
        }

        $context = 'beacon-usage/v1/' . $project . ($this->period === self::PERIOD_MONTH ? '/' . gmdate('Y-m', (int) ($this->now)()) : '');
        if ($context !== $this->context) {
            /** @var string $key */
            $key = $this->key->getValue();
            // @igor-ignore - Derived from configuration and the Beacon project (a service constant per period), no request data.
            $this->tokenKey = new SensitiveParameterValue(hash_hmac('sha256', $context, $key, true));
            // @igor-ignore - Derived from configuration and the Beacon project (a service constant per period), no request data.
            $this->context = $context;
        }

        /** @var string $tokenKey */
        $tokenKey = $this->tokenKey->getValue();

        return $tokenKey;
    }

    /**
     * The Beacon project id (empty without a DSN source: tests only), or null without a usable DSN.
     */
    private function project(): ?string
    {
        if (!$this->dsnSource instanceof MetricsDsnSource) {
            return '';
        }

        $dsn = $this->dsnSource->current();

        return $dsn instanceof BeaconDsn ? $dsn->getProjectId() : null;
    }

    private function check(): ?string
    {
        /** @var string $key */
        $key = $this->key->getValue();
        if ($key === '') {
            return self::MISSING;
        }

        if (strlen($key) < self::MIN_LENGTH) {
            return self::TOO_SHORT;
        }

        if (strlen(count_chars($key, 3)) < self::MIN_DISTINCT_BYTES) {
            return self::LOW_ENTROPY;
        }

        return $this->isFrameworkSecret($key) ? self::FRAMEWORK_SECRET : null;
    }

    private function isFrameworkSecret(#[SensitiveParameter] string $key): bool
    {
        try {
            if (!$this->parameters instanceof ContainerBagInterface || !$this->parameters->has('kernel.secret')) {
                return false;
            }

            $secret = $this->parameters->get('kernel.secret');
        } catch (Throwable) {
            return false;
        }

        return is_string($secret) && hash_equals($secret, $key);
    }
}
