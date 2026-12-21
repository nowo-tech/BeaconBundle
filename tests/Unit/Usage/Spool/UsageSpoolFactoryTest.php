<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage\Spool;

use Nowo\BeaconBundle\Usage\Spool\ApcuUsageSpool;
use Nowo\BeaconBundle\Usage\Spool\FileUsageSpool;
use Nowo\BeaconBundle\Usage\Spool\UsageSpoolFactory;
use Nowo\BeaconBundle\Usage\UsageKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function sys_get_temp_dir;

#[CoversClass(UsageSpoolFactory::class)]
final class UsageSpoolFactoryTest extends TestCase
{
    public function testApcuIsPreferredWhenEnabledUnlessFileIsAsked(): void
    {
        $dir = sys_get_temp_dir() . '/nowo-beacon-spool-factory';
        $key = new UsageKey('test-only-usage-key-0123456789abcdef');

        self::assertInstanceOf(ApcuUsageSpool::class, UsageSpoolFactory::create('auto', $dir, $key, 10, 10, null, '/srv/app|prod', true));
        self::assertInstanceOf(FileUsageSpool::class, UsageSpoolFactory::create('auto', $dir, $key, 10, 10, null, '/srv/app|prod', false));
        self::assertInstanceOf(FileUsageSpool::class, UsageSpoolFactory::create('file', $dir, null, 10, 0, null, '', true));
        self::assertInstanceOf(ApcuUsageSpool::isAvailable() ? ApcuUsageSpool::class : FileUsageSpool::class, UsageSpoolFactory::create('auto', $dir, null, 10, 0));
    }
}
