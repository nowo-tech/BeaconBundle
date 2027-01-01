<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\OutageKernel;

use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

/**
 * Application cache whose backend is down: it logs a warning, as Symfony's adapters do, and fails.
 */
final class FailingCache extends ArrayAdapter
{
    public function __construct(private readonly LoggerInterface $log)
    {
        parent::__construct();
    }

    public function getItem(mixed $key): CacheItem
    {
        $this->log->warning('Failed to fetch a key: the backend is down.');

        throw new RuntimeException('cache down');
    }
}
