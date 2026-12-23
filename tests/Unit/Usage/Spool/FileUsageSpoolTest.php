<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Unit\Usage\Spool;

use Nowo\BeaconBundle\Tests\Fixtures\ArrayLogger;
use Nowo\BeaconBundle\Usage\Spool\FileUsageSpool;
use Nowo\BeaconBundle\Usage\Spool\SpoolLines;
use Nowo\BeaconBundle\Usage\UsageBatch;
use Nowo\BeaconBundle\Usage\UsageWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function array_column;
use function array_filter;
use function array_sum;
use function array_unique;
use function array_values;
use function bin2hex;
use function chmod;
use function explode;
use function fclose;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fileowner;
use function fileperms;
use function filesize;
use function flock;
use function fopen;
use function glob;
use function is_dir;
use function is_file;
use function json_encode;
use function mkdir;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;
use function random_bytes;
use function rename;
use function rmdir;
use function str_repeat;
use function symlink;
use function sys_get_temp_dir;
use function time;
use function touch;
use function umask;
use function unlink;
use function usleep;

use const LOCK_EX;
use const LOCK_UN;
use const SIGKILL;

#[CoversClass(FileUsageSpool::class)]
#[CoversClass(SpoolLines::class)]
final class FileUsageSpoolTest extends TestCase
{
    use SpoolTestTrait;

    private const NS = 'k0123456789abcdef';

    private string $base;

    private ArrayLogger $logger;

    protected function setUp(): void
    {
        $this->base   = sys_get_temp_dir() . '/nowo-beacon-spool-test-' . bin2hex(random_bytes(6));
        $this->logger = new ArrayLogger();
        mkdir($this->base, 0700);
    }

    protected function tearDown(): void
    {
        $this->remove($this->base);
    }

    private function remove(string $dir): void
    {
        @chmod($dir, 0700);
        foreach ([...(glob($dir . '/*') ?: []), ...(glob($dir . '/.[!.]*') ?: [])] as $path) {
            @chmod($path, 0700);
            is_dir($path) ? $this->remove($path) : unlink($path);
        }

        @rmdir($dir);
    }

    private function spool(int $maxBytes = 8388608, ?float $now = null, string $namespace = self::NS, ?CacheItemPoolInterface $warnings = null, ?int $owner = null): FileUsageSpool
    {
        return new FileUsageSpool($this->base, $namespace, 2000, 20000, $maxBytes, $this->logger, $now === null ? null : static fn (): float => $now, $warnings, $owner === null ? null : static fn (): int => $owner);
    }

    private function dir(): string
    {
        return $this->base . '/' . self::NS;
    }

    /**
     * Counts still in the spool (log, claim files, outbox).
     *
     * @return list<string>
     */
    private function left(): array
    {
        return [...(glob($this->dir() . '/spool.log') ?: []), ...(glob($this->dir() . '/claim-*') ?: []), ...(glob($this->dir() . '/outbox.json') ?: [])];
    }

    /**
     * @return list<string>
     */
    private function sent(string $file): array
    {
        return array_values(array_filter(explode("\n", is_file($file) ? (string) file_get_contents($file) : ''), static fn (string $line): bool => $line !== ''));
    }

    public function testCountsOfSeveralProcessesAreSentOnceInOneBatch(): void
    {
        $this->spool()->push(self::window('home', 1, ['alice']));
        $this->spool()->push(self::window('home', 2, ['alice', 'bob']));
        $this->spool()->push(new UsageWindow([], 0, 0));

        $batches = $this->spool()->claim(self::encode());
        self::assertCount(1, $batches);
        [$ok, $tokens] = self::totals([$batches[0]->body]);
        self::assertSame(['home' => 3], $ok);
        self::assertCount(2, $tokens, 'a person counted by two processes is one person');
        self::assertSame([$this->dir() . '/outbox.json'], $this->left(), 'the claimed counts are deleted; only the batches wait for the answer');
        self::assertEquals($batches, $this->spool()->claim(self::encode()), 'kept (same ids) until the outbox is saved');

        $this->spool()->saveOutbox([]);
        self::assertFalse(is_file($this->dir() . '/' . FileUsageSpool::OUTBOX), 'nothing outlives the export');
        self::assertSame([], $this->spool()->claim(self::encode()));
    }

    public function testFilesAreOwnerOnlyWhateverTheUmask(): void
    {
        // @phpstan-ignore frankenphp.worker.noUmask (test: the files stay owner-only whatever the umask)
        $umask = umask(0);

        try {
            $spool = $this->spool();
            $spool->push(self::window('home', 1, ['alice']));
            $spool->lock();
            $spool->flushed(time());
            $spool->claim(static fn (): array => [new UsageBatch('batch-0001', '{}', self::HOUR)]);
            $spool->unlock();
            $spool->push(self::window('home', 1));
        } finally {
            // @phpstan-ignore frankenphp.worker.noUmask (test: restores the umask)
            umask($umask);
        }

        self::assertSame(0700, fileperms($this->dir()) & 0777);
        $this->spool(1)->push(self::window('home', 1));
        foreach ([FileUsageSpool::LOG, FileUsageSpool::OUTBOX, FileUsageSpool::LAST, FileUsageSpool::LOCK, FileUsageSpool::DROPPED] as $file) {
            self::assertSame(0600, fileperms($this->dir() . '/' . $file) & 0777, $file);
        }

        $this->remove($this->dir());
        mkdir($this->dir(), 0755);
        chmod($this->dir(), 0755);
        $this->spool()->push(self::window('home', 1));
        self::assertSame(0700, fileperms($this->dir()) & 0777, 'a directory others could read is closed first');
    }

    public function testOnlyAProcessWithCountsCreatesTheDirectory(): void
    {
        $spool = $this->spool();
        self::assertFalse($spool->due(time(), 60), 'nothing to do');
        self::assertFalse($spool->lock());
        $spool->push(new UsageWindow([], 0, 0));
        self::assertFalse(is_dir($this->dir()), 'a console command (no counts) never creates the directory (ZOQ-L1)');
        self::assertSame([], $this->logger->records);

        $spool->push(self::window('home', 1));
        self::assertTrue(is_dir($this->dir()));
        self::assertTrue($spool->due(time(), 60));
    }

    public function testADirectoryOfAnotherUserIsRefusedAndTheWarningIsThrottledAcrossProcesses(): void
    {
        $this->spool()->push(self::window('home', 1));
        $warnings = new ArrayAdapter();
        $other    = (int) fileowner($this->dir()) + 1;
        for ($request = 0; $request < 5; ++$request) {
            $spool = $this->spool(warnings: $warnings, owner: $other);
            $spool->push(self::window('home', 1));
            self::assertFalse($spool->due(time(), 60));
            self::assertFalse($spool->lock());
        }

        self::assertSame(['the spool directory is not usable: spool_dir must belong to the PHP process user, be writable and closed to others'], array_column(array_column($this->logger->records, 'context'), 'reason'), 'one warning for five requests');
        $spool = $this->spool();
        self::assertTrue($spool->lock());
        self::assertSame(['home' => 1], self::totals([$spool->claim(self::encode())[0]->body])[0], 'nothing was written by the refused processes');
        $spool->unlock();
    }

    public function testAReadOnlySpoolDirCountsNothingAndSaysWhyOnce(): void
    {
        chmod($this->base, 0500);
        $warnings = new ArrayAdapter();
        for ($request = 0; $request < 3; ++$request) {
            $spool = $this->spool(warnings: $warnings);
            $spool->push(self::window('home', 1));
            $spool->push(self::window('home', 1));
            self::assertFalse($spool->due(time(), 60));
            self::assertFalse($spool->lock());
        }

        self::assertFalse(is_dir($this->dir()));
        self::assertCount(1, $this->logger->records, 'throttled across processes');

        chmod($this->base, 0700);
        mkdir($this->dir(), 0700);
        chmod($this->dir(), 0500);
        $this->spool()->push(self::window('home', 1));
        self::assertCount(2, $this->logger->records, 'a read-only namespace directory is refused too');
    }

    public function testABrokenDroppedCounterOrWarningCacheIsLoggedNeverThrown(): void
    {
        $this->spool()->push(self::window('home', 1));
        mkdir($this->dir() . '/' . FileUsageSpool::DROPPED, 0700);
        $warnings = $this->createStub(CacheItemPoolInterface::class);
        $warnings->method('getItem')->willThrowException(new RuntimeException('cache down'));
        $spool = $this->spool(1, warnings: $warnings);
        $spool->push(self::window('home', 1));
        $spool->push(self::window('home', 1));
        rmdir($this->dir() . '/' . FileUsageSpool::DROPPED);

        self::assertSame(['the spool file cannot be opened'], array_column(array_column($this->logger->records, 'context'), 'reason'), 'once per process when the cache fails');
    }

    public function testAFullSpoolReportsEveryOverflowInDropped(): void
    {
        $spool = $this->spool(300);
        $spool->push(self::window('home', 2, ['alice']));
        for ($i = 0; $i < 2000; ++$i) {
            $this->spool(300)->push(self::window(str_repeat('long_route_', 20), 5, ['bob', 'carol']));
        }

        self::assertLessThan(300, (int) filesize($this->dir() . '/' . FileUsageSpool::LOG), 'bounded');
        self::assertLessThan(64, (int) filesize($this->dir() . '/' . FileUsageSpool::DROPPED), 'one counter, not a line per overflow');
        $spool->lock();
        $batches                     = $spool->claim(self::encode());
        [$ok, $tokens, , , $dropped] = self::totals([$batches[0]->body]);
        self::assertSame(['home' => 2], $ok);
        self::assertCount(1, $tokens);
        self::assertSame(10000, $dropped, 'all 2 000 overflows are reported (ZOQ-L3)');
        self::assertStringContainsString('"tokens":4000', $batches[0]->body);

        $spool->saveOutbox([]);
        $spool->push(self::window('home', 1));
        self::assertSame(['home' => 1], self::totals([$spool->claim(self::encode())[0]->body])[0], 'the counter was reset by the claim');
        $spool->unlock();
    }

    public function testAProcessCrashingAfterTheClaimLeavesTheBatchesWithTheirIds(): void
    {
        // Crash before the outbox was written (the encoder failed): the claim files are read again, once.
        $spool = $this->spool();
        $spool->push(self::window('home', 2));
        try {
            $spool->claim(static fn (): array => throw new RuntimeException('killed'));
            self::fail('the crash');
        } catch (RuntimeException) {
        }

        self::assertCount(1, glob($this->dir() . '/claim-*.log') ?: []);
        $spool->push(self::window('home', 1));
        $batches = $spool->claim(self::encode());
        self::assertSame(['home' => 3], self::totals([$batches[0]->body])[0], 'nothing lost, nothing twice');

        // Crash after the outbox was written, before the claim files were removed: the outbox wins, the files go.
        $spool->saveOutbox([]);
        $spool->push(self::window('home', 4));
        $claimed = $spool->claim(self::encode());
        file_put_contents($this->dir() . '/claim-00000000000000aa.log', SpoolLines::encode(self::window('home', 4)));
        file_put_contents($this->dir() . '/' . FileUsageSpool::OUTBOX, json_encode(['claims' => ['claim-00000000000000aa.log', '../escape.log', 7], 'batches' => [$claimed[0]->toArray(), ['id' => 'x']]]));
        $again = $spool->claim(self::encode());
        self::assertEquals($claimed, $again, 'sent again with the same ids: Beacon counts a batch once');
        self::assertSame([], glob($this->dir() . '/claim-*.log') ?: []);
    }

    public function testACrashedFlusherInAnotherProcessReleasesTheLockAndKeepsItsBatches(): void
    {
        if (!self::canFork()) {
            self::markTestSkipped('pcntl and posix are needed to fork FPM-like processes.');
        }

        $this->spool()->push(self::window('home', 3));
        $sent = $this->base . '/sent-by-child';
        self::fork([function () use ($sent): void {
            $spool = $this->spool();
            $spool->lock();
            foreach ($spool->claim(self::encode()) as $batch) {
                file_put_contents($sent, $batch->body . "\n");
            }
            // SIGKILL here: sent, but the outbox was never emptied and the lock never released.
        }]);

        $spool = $this->spool();
        self::assertTrue($spool->lock(), 'the lock of a dead process is gone');
        $batches = $spool->claim(self::encode());
        $spool->unlock();
        self::assertCount(1, $batches);
        self::assertSame(self::totals($this->sent($sent))[3], [$batches[0]->id], 'the same batch id again: Beacon ignores the duplicate');
    }

    public function testConcurrentProcessesNeverSendOrLoseTheSameCounts(): void
    {
        if (!self::canFork()) {
            self::markTestSkipped('pcntl and posix are needed to fork FPM-like processes.');
        }

        $sent     = $this->base . '/sent';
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

        [$ok, $tokens, $seen, $ids] = self::totals($this->sent($sent));
        self::assertSame(320, array_sum($ok), 'every count sent once');
        foreach ($ok as $count) {
            self::assertSame(40, $count);
        }

        self::assertCount(320, $tokens);
        self::assertSame(320, $seen, 'no token sent twice');
        self::assertSame($ids, array_values(array_unique($ids)));
        self::assertSame([], $this->left());
    }

    public function testTheFlushLockIsExclusiveAcrossProcesses(): void
    {
        if (!self::canFork()) {
            self::markTestSkipped('pcntl and posix are needed to fork FPM-like processes.');
        }

        $ready = $this->base . '/ready';
        $done  = $this->base . '/done';
        $this->spool()->push(self::window('home', 1));
        $pid = pcntl_fork();
        if ($pid === 0) {
            $spool = $this->spool();
            $spool->lock();
            touch($ready);
            while (!file_exists($done)) {
                usleep(10000);
            }

            posix_kill(posix_getpid(), SIGKILL);
        }

        while (!file_exists($ready)) {
            usleep(10000);
        }

        self::assertFalse($this->spool()->lock(), 'another process is flushing');
        touch($done);
        pcntl_waitpid($pid, $status);
        $spool = $this->spool();
        self::assertTrue($spool->lock());
        $spool->unlock();
        $spool->unlock();
    }

    public function testAWriterThatLosesTheRaceToAClaimWritesToTheNewFile(): void
    {
        if (!self::canFork()) {
            self::markTestSkipped('pcntl and posix are needed to fork FPM-like processes.');
        }

        $log   = $this->dir() . '/' . FileUsageSpool::LOG;
        $ready = $this->base . '/ready';
        $this->spool()->push(self::window('first', 1));
        $pid = pcntl_fork();
        if ($pid === 0) {
            // A claimer: holds the file's lock, then renames it away and lets the writer go.
            $handle = fopen($log, 'r');
            self::assertIsResource($handle);
            flock($handle, LOCK_EX);
            touch($ready);
            usleep(300000);
            rename($log, $this->dir() . '/claim-00000000000000bb.log');
            flock($handle, LOCK_UN);
            fclose($handle);
            posix_kill(posix_getpid(), SIGKILL);
        }

        while (!file_exists($ready)) {
            usleep(10000);
        }

        $this->spool()->push(self::window('second', 1));
        pcntl_waitpid($pid, $status);

        self::assertStringContainsString('"second"', (string) file_get_contents($log), 'written to the new spool file');
        self::assertStringNotContainsString('"second"', (string) file_get_contents($this->dir() . '/claim-00000000000000bb.log'));
        self::assertSame(['first' => 1, 'second' => 1], self::totals([$this->spool()->claim(self::encode())[0]->body])[0]);
    }

    public function testOldFilesExpireAndARotatedKeyEmptiesTheOldSpool(): void
    {
        $now = (float) time();
        $old = $this->spool(namespace: 'kaaaaaaaaaaaaaaaa');
        $old->push(self::window('home', 1, ['alice']));
        $old->lock();
        $old->flushed($now);
        $old->unlock();
        mkdir($this->base . '/not-a-spool', 0700);
        file_put_contents($this->base . '/not-a-spool/keep', 'x');
        mkdir($this->base . '/elsewhere', 0700);
        file_put_contents($this->base . '/elsewhere/' . FileUsageSpool::LOCK, 'x');
        symlink($this->base . '/elsewhere', $this->base . '/kbbbbbbbbbbbbbbbb');

        $spool = $this->spool(now: $now);
        $spool->push(self::window('fresh', 1));
        file_put_contents($this->dir() . '/claim-00000000000000cc.log', SpoolLines::encode(self::window('stale', 1)));
        touch($this->dir() . '/claim-00000000000000cc.log', (int) $now - FileUsageSpool::MAX_AGE - 1);

        $batches = $spool->claim(self::encode());
        self::assertSame(['fresh' => 1], self::totals([$batches[0]->body])[0], 'files older than 48 hours are deleted unread');
        self::assertFalse(is_dir($this->base . '/kaaaaaaaaaaaaaaaa'), 'the spool of the old key is gone');
        self::assertTrue(is_file($this->base . '/not-a-spool/keep'), 'nothing else is touched');
        self::assertTrue(is_file($this->base . '/elsewhere/' . FileUsageSpool::LOCK), 'a link is never followed (ZOQ-I2)');
        unlink($this->base . '/kbbbbbbbbbbbbbbbb');
    }

    public function testDueFollowsTheLastFlushOfAnyProcess(): void
    {
        $spool = $this->spool();
        $spool->push(self::window('home', 1));
        self::assertTrue($spool->due(1000.0, 60), 'never flushed');
        $spool->flushed(1000.0);
        $spool->flushed(1000.0);
        self::assertFalse($this->spool()->due(1059.0, 60));
        self::assertTrue($this->spool()->due(1060.0, 60));
    }

    public function testTheCleanupNeverRemovesTheLastFlushTime(): void
    {
        // The flush time comes from the caller's clock; the 48-hour cleanup runs on the spool's own.
        $spool = $this->spool(now: 1000.0 + 3 * FileUsageSpool::MAX_AGE);
        $spool->push(self::window('home', 1));
        self::assertTrue($spool->lock());
        $spool->flushed(1000.0);
        $spool->claim(self::encode());
        $spool->unlock();

        self::assertFalse($spool->due(1059.0, 60), 'min_interval still holds after the cleanup');
        self::assertTrue($spool->due(1060.0, 60));
    }

    public function testBrokenFilesNeverThrow(): void
    {
        $spool = $this->spool();
        $spool->push(new UsageWindow([self::HOUR => ["\xff" => [1, 0, 0, []]]], 0, 0));
        mkdir($this->dir() . '/' . FileUsageSpool::LOG);
        $spool->push(self::window('home', 1));
        mkdir($this->dir() . '/' . FileUsageSpool::LOCK);
        self::assertFalse($spool->lock());
        self::assertSame(['JsonException', 'the spool file cannot be opened'], array_column(array_column($this->logger->records, 'context'), 'reason'));
        rmdir($this->dir() . '/' . FileUsageSpool::LOG);

        file_put_contents($this->dir() . '/claim-00000000000000dd.log', SpoolLines::encode(self::window('unreadable', 1)));
        chmod($this->dir() . '/claim-00000000000000dd.log', 0);
        file_put_contents($this->dir() . '/' . FileUsageSpool::OUTBOX, '{not json');
        self::assertSame([], $spool->claim(self::encode()), 'an unreadable claim file is dropped');

        foreach (['[]', '{"claims":[],"batches":[]}', '"x"'] as $outbox) {
            file_put_contents($this->dir() . '/' . FileUsageSpool::OUTBOX, $outbox);
            self::assertSame([], $spool->claim(self::encode()));
        }

        $spool->push(self::window('home', 1));
        self::assertSame([], $spool->claim(static fn (): array => []), 'nothing to send (hours too old): nothing kept');
        self::assertFalse(file_exists($this->dir() . '/' . FileUsageSpool::OUTBOX));
    }
}
