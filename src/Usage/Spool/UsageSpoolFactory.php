<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage\Spool;

use Nowo\BeaconBundle\Usage\UsageKey;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

use function hash;
use function substr;

/**
 * Builds the shared store of a classic process model: APCu when it is enabled (and `store` allows it), otherwise the
 * file spool under `$dir`. Its namespace follows the usage key ({@see UsageKey::spoolNamespace()}), so a rotated key
 * empties the store of the old one.
 *
 * @internal
 */
final class UsageSpoolFactory
{
    /**
     * @param 'auto'|'file' $store 'file' never uses APCu
     */
    public static function create(
        string $store,
        string $dir,
        ?UsageKey $key,
        int $maxRoutes,
        int $maxTokens,
        ?LoggerInterface $logger = null,
        string $application = '',
        ?bool $apcu = null,
        ?CacheItemPoolInterface $cache = null,
    ): UsageSpoolInterface {
        $namespace = $key?->spoolNamespace() ?? 'counts';
        if ($store !== 'file' && ($apcu ?? ApcuUsageSpool::isAvailable())) {
            return new ApcuUsageSpool($namespace, $maxRoutes, $maxTokens, logger: $logger, application: 'a' . substr(hash('sha256', $application), 0, 16));
        }

        return new FileUsageSpool($dir, $namespace, $maxRoutes, $maxTokens, logger: $logger, warnings: $cache);
    }
}
