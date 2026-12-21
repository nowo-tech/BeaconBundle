<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage\Spool;

use APCUIterator;
use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Usage\Spool\ApcuUsageSpool;
use Nowo\BeaconBundle\Usage\Spool\SpoolLines;
use Nowo\BeaconBundle\Usage\UsageWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function apcu_delete;
use function apcu_exists;
use function apcu_fetch;
use function apcu_store;
use function array_column;
use function array_sum;
use function array_unique;
use function array_values;
use function bin2hex;
use function explode;
use function file_get_contents;
use function is_file;
use function preg_quote;
use function random_bytes;
use function str_repeat;
use function sys_get_temp_dir;
use function unlink;

/**
 * Runs where APCu is enabled for the CLI (`apc.enable_cli=1`): the Docker image and the CI coverage job.
 */
#[CoversClass(ApcuUsageSpool::class)]
final class ApcuUsageSpoolTest extends TestCase
{
    use SpoolTestTrait;

    private const APP = 'a0123456789abcdef';

    private string $namespace;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        if (!ApcuUsageSpool::isAvailable()) {
            self::markTestSkipped('APCu is not enabled for the CLI.');
        }

        $this->namespace = 'k' . bin2hex(random_bytes(8));
        $this->logger    = new ArrayLogger();
    }

    protected function tearDown(): void
    {
        if (ApcuUsageSpool::isAvailable()) {
            apcu_delete(new APCUIterator('/^' . preg_quote(ApcuUsageSpool::PREFIX, '/') . '/'));
        }
    }

    private function spool(int $maxBytes = 8388608, ?string $namespace = null, string $app = self::APP): ApcuUsageSpool
    {
        return new ApcuUsageSpool($namespace ?? $this->namespace, 2000, 20000, $maxBytes, $this->logger, $app);
    }

    private function key(string $name, ?string $namespace = null): string
    {
        return ApcuUsageSpool::PREFIX . self::APP . ':' . ($namespace ?? $this->namespace) . ':' . $name;
    }

    public function testCountsOfSeveralProcessesAreSentOnceAndTheOutboxKeepsTheIds(): void
    {
        $this->spool()->push(self::window('home', 1, ['alice']));
        $this->spool()->push(self::window('home', 2, ['alice', 'bob']));
        $this->spool()->push(new UsageWindow([], 0, 0));

        $batches = $this->spool()->claim(self::encode());
        self::assertCount(1, $batches);
        [$ok, $tokens] = self::totals([$batches[0]->body]);
        self::assertSame(['home' => 3], $ok);
        self::assertCount(2, $tokens);
        self::assertFalse(apcu_exists($this->key('seg:1')));
        self::assertSame(0, apcu_fetch($this->key('bytes')));
        self::assertEquals($batches, $this->spool()->claim(self::encode()), 'kept (same ids) until the outbox is saved');

        $this->spool()->saveOutbox([]);
        self::assertFalse(apcu_exists($this->key('outbox')));
        self::assertSame([], $this->spool()->claim(self::encode()));
        $this->spool()->push(self::window('home', 1));
        self::assertSame([], $this->spool()->claim(static fn (): array => []), 'nothing to send (hours too old): nothing kept');
        self::assertFalse(apcu_exists($this->key('outbox')));
    }

    public function testAFullSpoolReportsEveryOverflowInDropped(): void
    {
        $spool = $this->spool(300);
        $spool->push(self::window('home', 2, ['alice']));
        for ($i = 0; $i < 2000; ++$i) {
            $this->spool(300)->push(self::window(str_repeat('long_route_', 20), 5, ['bob', 'carol']));
        }

        self::assertLessThanOrEqual(300, apcu_fetch($this->key('bytes')), 'bounded');
        $batches                     = $spool->claim(self::encode());
        [$ok, $tokens, , , $dropped] = self::totals([$batches[0]->body]);
        self::assertSame(['home' => 2], $ok);
        self::assertCount(1, $tokens);
        self::assertSame(10000, $dropped, 'all 2 000 overflows are reported (ZOQ-L3)');
        self::assertStringContainsString('"tokens":4000', $batches[0]->body);
        self::assertSame(0, apcu_fetch($this->key('dropped_requests')));

        $spool->saveOutbox([]);
        $spool->push(self::window('home', 1));
        self::assertSame(['home' => 1], self::totals([$spool->claim(self::encode())[0]->body])[0], 'the counters were reset by the claim');
    }

    public function testACrashBeforeOrAfterTheOutboxLosesNothingAndSendsNothingTwice(): void
    {
        $spool = $this->spool();
        $spool->push(self::window('home', 2));
        try {
            $spool->claim(static fn (): array => throw new RuntimeException('killed'));
            self::fail('the crash');
        } catch (RuntimeException) {
        }

        $spool->push(self::window('home', 1));
        $claimed = $spool->claim(self::encode());
        self::assertSame(['home' => 3], self::totals([$claimed[0]->body])[0]);

        // Crash after the outbox was stored, before the segments were deleted.
        apcu_store($this->key('seg:50'), SpoolLines::encode(self::window('home', 3)));
        apcu_store($this->key('outbox'), ['claims' => [$this->key('seg:50'), 7], 'batches' => [$claimed[0]->toArray(), ['id' => 'x']]]);
        self::assertEquals($claimed, $spool->claim(self::encode()), 'the same ids again');
        self::assertFalse(apcu_exists($this->key('seg:50')));

        apcu_store($this->key('outbox'), 'broken');
        self::assertSame([], $spool->claim(self::encode()));
    }

    public function testConcurrentProcessesNeverSendOrLoseTheSameCounts(): void
    {
        if (!self::canFork()) {
            self::markTestSkipped('pcntl and posix are needed to fork FPM-like processes.');
        }

        $sent     = sys_get_temp_dir() . '/nowo-beacon-apcu-sent-' . $this->namespace;
        $children = [];
        for ($c = 0; $c < 8; ++$c) {
            $children[] = function (int $child) use ($sent): void {
                for ($i = 0; $i < 40; ++$i) {
                    $spool = $this->spool();
                    $spool->push(self::window('r' . $child, 1, [$child . '-' . $i]));
                    if ($i % 5 === 0) {
                        self::flushInto($spool, $sent);
                    }
                }
            };
        }

        self::fork($children);
        self::flushInto($this->spool(), $sent);

        $bodies = [];
        foreach (explode("\n", is_file($sent) ? (string) file_get_contents($sent) : '') as $line) {
            if ($line !== '') {
                $bodies[] = $line;
            }
        }

        @unlink($sent);
        [$ok, $tokens, $seen, $ids] = self::totals($bodies);
        self::assertSame(320, array_sum($ok), 'every count sent once');
        self::assertCount(320, $tokens);
        self::assertSame(320, $seen, 'no token sent twice');
        self::assertSame($ids, array_values(array_unique($ids)));
        self::assertSame(0, apcu_fetch($this->key('bytes')));
    }

    public function testTheLockIsExclusiveAndADeadHolderExpires(): void
    {
        $first = $this->spool();
        self::assertTrue($first->lock());
        self::assertFalse($this->spool()->lock(), 'another process is flushing');
        $first->unlock();
        $first->unlock();
        self::assertTrue($this->spool()->lock(), 'held until unlock(), or ' . ApcuUsageSpool::LOCK_TTL . ' s if the holder dies');
    }

    public function testARotatedKeyEmptiesTheOldStoreButNeverAnotherApp(): void
    {
        $old = $this->spool(namespace: 'kaaaaaaaaaaaaaaaa');
        $old->push(self::window('home', 1, ['alice']));
        $old->flushed(1000.0);
        $other = $this->spool(app: 'affffffffffffffff');
        $other->push(self::window('home', 1, ['alice']));

        $spool = $this->spool();
        self::assertTrue($spool->due(1000.0, 60));
        $spool->push(self::window('fresh', 1));
        $spool->claim(self::encode());
        self::assertFalse(apcu_exists($this->key('seg:1', 'kaaaaaaaaaaaaaaaa')), 'the store of the old key is gone');
        self::assertFalse(apcu_exists($this->key('last', 'kaaaaaaaaaaaaaaaa')));
        self::assertTrue(apcu_exists(ApcuUsageSpool::PREFIX . 'affffffffffffffff:' . $this->namespace . ':seg:1'), 'another application on the same pool keeps its counts');

        $spool->flushed(1000.0);
        self::assertFalse($spool->due(1059.0, 60));
        self::assertTrue($spool->due(1060.0, 60));
    }

    public function testFailuresAreLoggedNeverThrown(): void
    {
        $spool = $this->spool();
        $spool->push(new UsageWindow([self::HOUR => ["\xff" => [1, 0, 0, []]]], 0, 0));
        apcu_store($this->key('seq'), 'not a number');
        $spool->push(self::window('home', 1));

        self::assertSame(['JsonException', 'APCu refused the counts (full?)'], array_column(array_column($this->logger->records, 'context'), 'reason'));
    }
}
