<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Metrics;

use Nowo\BeaconBundle\Credentials\BeaconCredentialsResolver;
use Nowo\BeaconBundle\Dsn\BeaconDsn;
use Nowo\BeaconBundle\Dsn\BeaconDsnParser;
use Nowo\BeaconBundle\Dsn\InvalidBeaconDsnException;
use SensitiveParameter;

use function trim;

/**
 * The DSN the metrics exporter posts to: the effective one of the credentials resolver when a provider is
 * configured (so a rotation is followed), otherwise the configured DSN, parsed once. Never throws; null means "no
 * usable DSN, send nothing".
 *
 * @internal
 */
final class MetricsDsnSource
{
    private ?BeaconDsn $parsed = null;

    private bool $tried = false;

    public function __construct(
        private readonly BeaconDsnParser $parser,
        #[SensitiveParameter]
        private readonly string $dsn,
        private readonly ?BeaconCredentialsResolver $resolver = null,
    ) {
    }

    /**
     * Current DSN, or null.
     */
    public function current(): ?BeaconDsn
    {
        if ($this->resolver instanceof BeaconCredentialsResolver) {
            return $this->resolver->resolve()->dsn();
        }

        if (!$this->tried) {
            // @igor-ignore - Parsed once from configuration (a service constant), no request data.
            $this->tried = true;
            try {
                // @igor-ignore - Parsed once from configuration (a service constant), no request data.
                $this->parsed = $this->parser->parse(trim($this->dsn));
            } catch (InvalidBeaconDsnException) {
                // @igor-ignore - Parsed once from configuration (a service constant), no request data.
                $this->parsed = null;
            }
        }

        return $this->parsed;
    }
}
