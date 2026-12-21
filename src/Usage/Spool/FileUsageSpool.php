<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Usage\Spool;

use Closure;
use JsonException;
use Nowo\BeaconBundle\Usage\UsageAggregator;
use Nowo\BeaconBundle\Usage\UsageBatch;
use Nowo\BeaconBundle\Usage\UsageWindow;
use Psr\Log\LoggerInterface;
use Throwable;

use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function filemtime;
use function fileperms;
use function filesize;
use function flock;
use function fopen;
use function fstat;
use function fwrite;
use function glob;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rename;
use function rmdir;
use function stat;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function touch;
use function unlink;

use const GLOB_ONLYDIR;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_UN;

/**
 * {@see UsageSpoolInterface} in files, for hosts without APCu: `<base>/<namespace>/` (mode 0700, files 0600).
 *
 * - `spool.log`: processes append their counts as {@see SpoolLines} under `flock`; a writer that finds the file renamed
 *   under it (a claim) writes to the new one. Above `$maxBytes` only a `dropped` line is added, so the overflow is
 *   reported; past a further 64 KiB nothing is written.
 * - Claim (under the `lock` file's `flock`): `spool.log` is renamed `claim-<id>.log`, every claim file is read (after
 *   waiting for a writer still appending), the batches are written to `outbox.json` together with the names of the
 *   claim files they came from, and only then are the claim files removed. After a crash, an outbox removes the claim
 *   files it names before it is sent again (same batch ids), and leftover claim files are claimed: nothing is sent
 *   twice or lost.
 * - Files older than 48 hours, and the directories of other namespaces (another usage key), are removed on claim.
 *
 * @internal
 */
final class FileUsageSpool implements UsageSpoolInterface
{
    public const LOG = 'spool.log';

    public const OUTBOX = 'outbox.json';

    public const LAST = 'last';

    public const LOCK = 'lock';

    public const MAX_AGE = 172800;

    /** Room above `$maxBytes` for `dropped` lines. */
    public const DROPPED_ROOM = 65536;

    public const NAMESPACE_PATTERN = '/^(counts|k[0-9a-f]{16})$/';

    private const FILE_PATTERN = '/^(claim-[0-9a-f]{16}\.log|\.tmp-[0-9a-f]{16}|outbox\.json|spool\.log|last|lock)$/';

    private readonly string $dir;

    private ?bool $ready = null;

    /** @var resource|null */
    private $lock;

    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param (Closure(): float)|null $now Unix time in seconds; injectable for tests
     */
    public function __construct(
        private readonly string $baseDir,
        private readonly string $namespace,
        private readonly int $maxRoutes = UsageAggregator::MAX_ROUTES,
        private readonly int $maxTokens = UsageAggregator::MAX_TOKENS,
        private readonly int $maxBytes = 8388608,
        private readonly ?LoggerInterface $logger = null,
        ?Closure $now = null,
    ) {
        $this->dir = $baseDir . '/' . $namespace;
        $this->now = $now ?? static fn (): float => microtime(true);
    }

    public function push(UsageWindow $window): void
    {
        if ($window->isEmpty() || !$this->ready()) {
            return;
        }

        try {
            $lines = SpoolLines::encode($window);
            $path  = $this->dir . '/' . self::LOG;
            clearstatcache(true, $path);
            $size = is_file($path) ? (int) filesize($path) : 0;
            if ($size + strlen($lines) > $this->maxBytes) {
                if ($size > $this->maxBytes + self::DROPPED_ROOM) {
                    return;
                }

                [$requests, $tokens] = SpoolLines::totals($window);
                $lines               = SpoolLines::dropped($requests, $tokens);
            }

            $this->append($path, $lines);
        } catch (Throwable $exception) {
            $this->failed($exception::class);
        }
    }

    public function due(float $now, int $interval): bool
    {
        if (!$this->ready()) {
            return false;
        }

        $path = $this->dir . '/' . self::LAST;
        clearstatcache(true, $path);
        $last = @filemtime($path);

        return $last === false || $now - $last >= $interval;
    }

    public function lock(): bool
    {
        if (!$this->ready()) {
            return false;
        }

        $handle = @fopen($this->dir . '/' . self::LOCK, 'c');
        if ($handle === false) {
            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }

        // @igor-ignore - Lock handle of the current flush, released by unlock() in the same terminate.
        $this->lock = $handle;

        return true;
    }

    public function unlock(): void
    {
        if ($this->lock === null) {
            return;
        }

        flock($this->lock, LOCK_UN);
        fclose($this->lock);
        // @igor-ignore - Lock handle of the current flush, released here.
        $this->lock = null;
    }

    public function claim(Closure $encode): array
    {
        $this->purge();
        $outbox = $this->readOutbox();
        if ($outbox !== null) {
            foreach ($outbox['claims'] as $claim) {
                @unlink($this->dir . '/' . $claim);
            }

            return $outbox['batches'];
        }

        $log = $this->dir . '/' . self::LOG;
        if (is_file($log)) {
            @rename($log, $this->dir . '/claim-' . bin2hex(random_bytes(8)) . '.log');
        }

        $claims = [];
        foreach (self::files($this->dir) as $name => $path) {
            if (str_starts_with($name, 'claim-')) {
                $claims[] = $path;
            }
        }

        $aggregator = new UsageAggregator($this->maxRoutes, $this->maxTokens);
        foreach ($claims as $claim) {
            SpoolLines::read($this->readLocked($claim), $aggregator);
        }

        if ($claims === []) {
            return [];
        }

        $batches = $encode($aggregator->drain());
        $names   = [];
        foreach ($claims as $claim) {
            $names[] = basename($claim);
        }

        $this->writeOutbox($batches, $names);
        foreach ($claims as $claim) {
            @unlink($claim);
        }

        if ($batches === []) {
            $this->writeOutbox([], []);
        }

        return $batches;
    }

    public function saveOutbox(array $batches): void
    {
        $this->writeOutbox($batches, []);
    }

    public function flushed(float $now): void
    {
        $path = $this->dir . '/' . self::LAST;
        if (!is_file($path) && @file_put_contents($path, '') !== false) {
            @chmod($path, 0600);
        }

        @touch($path, (int) $now);
    }

    /**
     * Creates the directory (0700) once per process; refuses one that others can read and that cannot be fixed.
     */
    private function ready(): bool
    {
        if ($this->ready !== null) {
            return $this->ready;
        }

        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0700, true);
        }

        clearstatcache(true, $this->dir);
        $perms = @fileperms($this->dir);
        if ($perms !== false && ($perms & 0077) !== 0) {
            @chmod($this->dir, 0700);
            clearstatcache(true, $this->dir);
            $perms = @fileperms($this->dir);
        }

        // @igor-ignore - Checked once per process: a server capability, no request data.
        $this->ready = is_dir($this->dir) && $perms !== false && ($perms & 0077) === 0;
        if (!$this->ready) {
            $this->failed('the spool directory cannot be created with owner-only access');
        }

        return $this->ready;
    }

    /**
     * Appends under `flock`; if the file was renamed (claimed) between open and lock, writes to the new one.
     */
    private function append(string $path, string $lines): void
    {
        for ($try = 0; $try < 3; ++$try) {
            $created = !is_file($path);
            $handle  = @fopen($path, 'a');
            if ($handle === false) {
                $this->failed('the spool file cannot be opened');

                return;
            }

            if ($created) {
                @chmod($path, 0600);
            }

            flock($handle, LOCK_EX);
            $open = fstat($handle);
            clearstatcache(true, $path);
            $current = @stat($path);
            if (is_array($open) && is_array($current) && $open['ino'] === $current['ino'] && $open['dev'] === $current['dev']) {
                fwrite($handle, $lines);
                flock($handle, LOCK_UN);
                fclose($handle);

                return;
            }

            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Contents of a claim file, after the writers that still hold its lock are done.
     */
    private function readLocked(string $path): string
    {
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return '';
        }

        flock($handle, LOCK_EX);
        $text = stream_get_contents($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        return is_string($text) ? $text : '';
    }

    /**
     * @return array{claims: list<string>, batches: list<UsageBatch>}|null
     */
    private function readOutbox(): ?array
    {
        $text = @file_get_contents($this->dir . '/' . self::OUTBOX);
        if (!is_string($text) || $text === '') {
            return null;
        }

        try {
            $data = json_decode($text, true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (!is_array($data) || !is_array($data['claims'] ?? null) || !is_array($data['batches'] ?? null)) {
            return null;
        }

        $claims = [];
        foreach ($data['claims'] as $claim) {
            if (is_string($claim) && preg_match('/^claim-[0-9a-f]{16}\.log$/', $claim) === 1) {
                $claims[] = $claim;
            }
        }

        $batches = [];
        foreach ($data['batches'] as $batch) {
            $batch = UsageBatch::fromArray($batch);
            if ($batch instanceof UsageBatch) {
                $batches[] = $batch;
            }
        }

        return $batches === [] && $claims === [] ? null : ['claims' => $claims, 'batches' => $batches];
    }

    /**
     * Replaces the outbox atomically (temporary file, 0600, rename); an empty one is removed.
     *
     * @param list<UsageBatch> $batches
     * @param list<string> $claims
     */
    private function writeOutbox(array $batches, array $claims): void
    {
        $path = $this->dir . '/' . self::OUTBOX;
        if ($batches === [] && $claims === []) {
            @unlink($path);

            return;
        }

        $data = [];
        foreach ($batches as $batch) {
            $data[] = $batch->toArray();
        }

        $tmp = $this->dir . '/.tmp-' . bin2hex(random_bytes(8));
        file_put_contents($tmp, '');
        @chmod($tmp, 0600);
        file_put_contents($tmp, json_encode(['claims' => $claims, 'batches' => $data], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        rename($tmp, $path);
    }

    /**
     * Removes the files older than 48 hours, and the spools of other namespaces (a rotated usage key).
     */
    private function purge(): void
    {
        $limit = ($this->now)() - self::MAX_AGE;
        foreach (self::files($this->dir) as $name => $file) {
            $mtime = @filemtime($file);
            if ($name !== self::LOCK && $mtime !== false && $mtime < $limit) {
                @unlink($file);
            }
        }

        foreach (glob($this->baseDir . '/*', GLOB_ONLYDIR) ?: [] as $other) {
            $name = basename($other);
            if ($name === $this->namespace || preg_match(self::NAMESPACE_PATTERN, $name) !== 1) {
                continue;
            }

            foreach (self::files($other) as $file) {
                @unlink($file);
            }

            @rmdir($other);
        }
    }

    /**
     * The files of a spool directory, by name (nothing else in it is touched).
     *
     * @return array<string, string>
     */
    private static function files(string $dir): array
    {
        $files = [];
        foreach ([...(glob($dir . '/*') ?: []), ...(glob($dir . '/.tmp-*') ?: [])] as $path) {
            $name = basename($path);
            if (preg_match(self::FILE_PATTERN, $name) === 1) {
                $files[$name] = $path;
            }
        }

        return $files;
    }

    private function failed(string $reason): void
    {
        $this->logger?->warning('Beacon usage spool unavailable; these counts are lost.', ['reason' => $reason]);
    }
}
