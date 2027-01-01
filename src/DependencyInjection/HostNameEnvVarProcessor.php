<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\DependencyInjection;

use Closure;
use Symfony\Component\DependencyInjection\EnvVarProcessorInterface;

use function gethostname;
use function is_string;

/**
 * Host name of the machine that runs the process (`nowo_beacon.server_name` unset, 1.31.0): the parameter
 * `nowo.beacon.server_name` holds {@see PLACEHOLDER}, so the container asks for the name when it runs instead of
 * keeping the name of the machine that compiled it (an image built elsewhere). No environment variable is read.
 *
 * @internal
 */
final class HostNameEnvVarProcessor implements EnvVarProcessorInterface
{
    public const PLACEHOLDER = '%env(nowo_beacon_host:server_name)%';

    /** @var Closure(): (false|string) */
    private readonly Closure $hostName;

    /**
     * @param (Closure(): (false|string))|null $hostName injectable for tests
     */
    public function __construct(?Closure $hostName = null)
    {
        $this->hostName = $hostName ?? gethostname(...);
    }

    public function getEnv(string $prefix, string $name, Closure $getEnv): string
    {
        $hostName = ($this->hostName)();

        return is_string($hostName) && $hostName !== '' ? $hostName : 'unknown';
    }

    /**
     * @return array<string, string>
     */
    public static function getProvidedTypes(): array
    {
        return ['nowo_beacon_host' => 'string'];
    }
}
