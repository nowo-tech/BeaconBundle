<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage;

use LogicException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use SensitiveParameterValue;
use Symfony\Component\DependencyInjection\ParameterBag\ContainerBagInterface;
use Throwable;

use function hash_equals;
use function hash_hmac;
use function is_string;
use function strlen;

/**
 * The usage key (`nowo_beacon.usage.key`, an environment variable) and the one place where a user identifier is used:
 * {@see token()} returns HMAC-SHA-256(key, identifier) and nothing keeps the identifier.
 *
 * The key is checked once per process: missing, shorter than {@see MIN_LENGTH} bytes, or equal to the framework secret
 * (`kernel.secret`) means "count nobody", and one warning per process says why (never the key). It never falls back to
 * another secret. The key is held in a {@see SensitiveParameterValue}: dumps and traces never show it, and the object
 * cannot be serialized.
 *
 * @internal
 */
final class UsageKey
{
    /** Shortest key accepted, in bytes (32 random bytes, e.g. `openssl rand -base64 48`). */
    public const MIN_LENGTH = 32;

    public const MISSING = 'the usage key is not set (nowo_beacon.usage.key, e.g. %env(BEACON_USAGE_KEY)%)';

    public const TOO_SHORT = 'the usage key is shorter than 32 bytes';

    public const FRAMEWORK_SECRET = 'the usage key is the framework secret (kernel.secret); use a dedicated key';

    private readonly SensitiveParameterValue $key;

    private ?string $problem = null;

    private bool $checked = false;

    public function __construct(
        #[SensitiveParameter]
        ?string $key,
        private readonly ?ContainerBagInterface $parameters = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
        $this->key = new SensitiveParameterValue($key ?? '');
    }

    /**
     * Raw 32-byte token of a user identifier, or null when no valid key is configured or the identifier is empty.
     */
    public function token(#[SensitiveParameter] string $identifier): ?string
    {
        if ($identifier === '' || $this->problem() !== null) {
            return null;
        }

        /** @var string $key */
        $key = $this->key->getValue();

        return hash_hmac('sha256', $identifier, $key, true);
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
