<?php
namespace App\Support;

use App\Core\Logger;

/**
 * Small file-backed cache over storage/cache.
 *
 * The project has a storage/cache folder but no cache class, so this is the
 * thin layer that uses it: JSON entries (never unserialize), atomic writes,
 * a TTL, and namespace-wide invalidation.
 *
 * Invalidation uses a per-namespace version token that is part of every file
 * name. invalidate() swaps the token, which makes every existing entry
 * unreachable at once without scanning for keys. remember() reads the token
 * BEFORE it runs the compute callback, so a request that began before an
 * invalidation can only write under the old token: it cannot re-seed the
 * cache with data that predates the change.
 *
 * Every filesystem problem degrades to "no cache": the callback runs and its
 * result is returned. The database stays the source of truth.
 */
final class FileCache {
    private const VERSION_FILE = '_version';
    private const GC_MAX_AGE = 86400;
    private const GC_ODDS = 50; // 1 in N writes sweeps long-expired files
    private const CLEANUP_TMP_AGE = 3600; // an atomicWrite() temp file this old is orphaned
    private const CLEANUP_MAX_DEPTH = 8;
    private const ENTRY_NAME = '/^([a-f0-9]{16})-[a-f0-9]{40}\.json$/';
    private const TMP_NAME = '/^(?:_version|[a-f0-9]{16}-[a-f0-9]{40}\.json)\.[a-f0-9]{8}\.tmp$/';

    // Permanent entries: namespaces with this prefix never expire, are never swept, and can never
    // be invalidated. Expiry is 2100-01-01 UTC (needs a 64-bit PHP, as XAMPP and Namecheap have).
    private const PERMANENT_PREFIX = 'perm-';
    private const PERMANENT_EXPIRES = 4102444800;

    /** @var array<string, ?string> */
    private array $versions = [];
    private bool $reported = false;

    /** @var list<string> "key=hit|miss|bypass|off" for the current request. */
    private array $trace = [];

    public function __construct(private string $baseDir) {}

    public function remember(string $namespace, string $key, int $ttl, callable $compute,
        ?callable $shouldStore = null
    ): mixed {
        $version = $this->version($namespace);

        if ($version === null) {
            $this->note($key, 'off'); // cache unavailable: straight to the database
            return $compute();
        }

        $path = $this->entryPath($namespace, $version, $key);
        $hit = $this->read($path, $key);

        if ($hit !== null) {
            $this->note($key, 'hit');
            return $hit['value'];
        }

        $this->note($key, 'miss');
        $value = $compute();

        if ($shouldStore === null || $shouldStore($value)) {
            $this->write($namespace, $path, $key, $value, $ttl);
        }

        return $value;
    }

    /**
     * Like remember(), for data that never changes (archived public winners). Only namespaces
     * starting with 'perm-' are accepted. The entry does not expire, the 24-hour sweep skips the
     * namespace, and invalidate() refuses it. If the files are lost the callback runs again, so it
     * must rebuild from immutable database snapshots, never from live tables.
     */
    public function rememberPermanent(string $namespace, string $key, callable $compute,
        ?callable $shouldStore = null
    ): mixed {
        if (!self::isPermanentNamespace($namespace)) {
            throw new \InvalidArgumentException(
                "Permanent entries need a namespace starting with '" . self::PERMANENT_PREFIX . "'."
            );
        }

        return $this->remember($namespace, $key, self::PERMANENT_EXPIRES - time(), $compute, $shouldStore);
    }

    /** Diagnostics only. */
    public function note(string $key, string $result): void {
        $this->trace[] = preg_replace('/[^A-Za-z0-9:_.-]/', '', $key) . '=' . $result;
    }

    /** @return list<string> */
    public function trace(): array {
        return $this->trace;
    }

    /** Make every entry in the namespace unreachable and remove the files. */
    public function invalidate(string $namespace): void {
        if (self::isPermanentNamespace($namespace)) {
            throw new \LogicException('Permanent cache namespaces cannot be invalidated.');
        }

        unset($this->versions[$namespace]);
        $dir = $this->directory($namespace);

        if ($dir === null) {
            return;
        }

        $token = bin2hex(random_bytes(8));

        if ($this->atomicWrite($dir . '/' . self::VERSION_FILE, $token)) {
            $this->versions[$namespace] = $token;
        } else {
            $this->report('Unable to write the cache version file.');
        }

        // Entries under the previous token are unreachable now; remove them.
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            @unlink($file);
        }
    }

    /**
     * Sweep the whole cache tree and delete what can never be served again:
     * expired, corrupted and badly named *.json entries, entries under an
     * outdated namespace version token, and orphaned atomicWrite() temp files.
     * Directories left empty are removed bottom-up. A directory whose only
     * remaining item is its _version file holds no live entry, so that file
     * goes too (re-checked just before deleting) and then the directory.
     * The root and any directory holding a live entry are always kept.
     *
     * Safety: symlinks are never followed or deleted, every deletion is
     * re-checked to resolve inside the cache root, files that changed since
     * they were inspected are left alone, temp files still locked by a writer
     * are skipped, and unknown files (.gitkeep, ...) are never touched.
     * Per-file filesystem errors are reported as "skipped", never thrown.
     *
     * @param int  $tmpMaxAge Seconds before a temp file (or a new empty directory) counts as abandoned.
     * @param bool $dryRun    Report what would be removed without deleting anything.
     * @return array{root: string, dry_run: bool, scanned: int, kept: int,
     *     removed: list<array{path: string, reason: string}>,
     *     skipped: list<array{path: string, reason: string}>}
     * @throws \RuntimeException When the cache root is missing or unusable.
     */
    public function cleanup(int $tmpMaxAge = self::CLEANUP_TMP_AGE, bool $dryRun = false): array {
        $base = rtrim($this->baseDir, '/\\');
        $root = $base === '' ? false : realpath($base);

        // Refuse a missing root, and a filesystem root ("/" or "C:\").
        if ($root === false || !is_dir($root) || dirname($root) === $root) {
            throw new \RuntimeException('Cache root is missing or unusable: ' . $this->baseDir);
        }

        $report = ['root' => $root, 'dry_run' => $dryRun, 'scanned' => 0, 'kept' => 0, 'removed' => [], 'skipped' => []];
        $this->sweep($root, $root, 0, max(0, $tmpMaxAge), $dryRun, $report);
        return $report;
    }

    private static function isPermanentNamespace(string $namespace): bool {
        return str_starts_with($namespace, self::PERMANENT_PREFIX);
    }

    // -------------------------------------------------------------------------
    private function version(string $namespace): ?string {
        if (array_key_exists($namespace, $this->versions)) {
            return $this->versions[$namespace];
        }

        $token = null;

        try {
            $dir = $this->directory($namespace);

            if ($dir !== null) {
                $token = $this->readToken($dir);

                if ($token === null) {
                    $fresh = bin2hex(random_bytes(8));
                    $token = $this->atomicWrite($dir . '/' . self::VERSION_FILE, $fresh) ? $fresh : null;
                }
            }
        } catch (\Throwable $e) {
            $this->report($e->getMessage());
        }

        return $this->versions[$namespace] = $token;
    }

    private function directory(string $namespace): ?string {
        if (!preg_match('/^[a-z0-9_-]+$/', $namespace)) {
            return null;
        }

        $dir = rtrim($this->baseDir, '/\\') . '/' . $namespace;

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            $this->report('Cache directory is not writable: ' . $dir);
            return null;
        }

        return $dir;
    }

    private function entryPath(string $namespace, string $version, string $key): string {
        return rtrim($this->baseDir, '/\\') . '/' . $namespace . '/' . $version . '-' . sha1($key) . '.json';
    }

    /** @return array{key: string, expires: int, value: mixed}|null */
    private function read(string $path, string $key): ?array {
        $raw = @file_get_contents($path);

        if ($raw === false) {
            return null;
        }

        $entry = json_decode($raw, true);

        if (!is_array($entry)
            || ($entry['key'] ?? null) !== $key
            || (int) ($entry['expires'] ?? 0) < time()
            || !array_key_exists('value', $entry)
        ) {
            return null; // expired or unreadable: it will be overwritten
        }

        return $entry;
    }

    private function write(string $namespace, string $path, string $key, mixed $value, int $ttl): void {
        try {
            $json = json_encode(
                ['key' => $key, 'expires' => time() + $ttl, 'value' => $value],
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            );

            if (!$this->atomicWrite($path, $json)) {
                $this->report('Unable to write a cache entry.');
                return;
            }

            if (!self::isPermanentNamespace($namespace)
                && random_int(1, self::GC_ODDS) === 1
                && ($dir = $this->directory($namespace)) !== null
            ) {
                $this->collectGarbage($dir);
            }
        } catch (\Throwable $e) {
            $this->report($e->getMessage());
        }
    }

    private function atomicWrite(string $path, string $contents): bool {
        $tmp = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (@file_put_contents($tmp, $contents, LOCK_EX) === false) {
            return false;
        }

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    private function collectGarbage(string $dir): void {
        if (self::isPermanentNamespace(basename($dir))) {
            return; // second guard: a permanent namespace is never swept
        }

        $cutoff = time() - self::GC_MAX_AGE;
        $files = array_merge(glob($dir . '/*.json') ?: [], glob($dir . '/*.tmp') ?: []);

        foreach ($files as $file) {
            if ((int) @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }

    /** The namespace's current version token, or null when missing or malformed. */
    private function readToken(string $dir): ?string {
        $stored = @file_get_contents($dir . '/' . self::VERSION_FILE);

        return is_string($stored) && preg_match('/^[a-f0-9]{16}$/', trim($stored)) ? trim($stored) : null;
    }

    /**
     * One directory level of cleanup(); recurses into real subdirectories.
     *
     * @param array<string, mixed> $report
     * @return int Entries left in $dir afterwards (0 = empty, or would be after a dry run).
     */
    private function sweep(string $root, string $dir, int $depth, int $grace, bool $dryRun, array &$report): int {
        clearstatcache();
        $names = @scandir($dir);

        if ($names === false) {
            $this->cleanupNote($report, 'skipped', $root, $dir, 'unreadable-directory');
            return 1; // unknown contents: never treat it as empty
        }

        $token = $this->readToken($dir);
        $now = time();
        $left = 0;
        $dirMtime = (int) @filemtime($dir); // before we change its contents
        $versionPath = null;
        $versionSignature = null;

        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $name;
            $report['scanned']++;

            if (is_link($path)) { // never follow or delete links
                $this->cleanupNote($report, 'skipped', $root, $path, 'symlink');
                $left++;
                continue;
            }

            if (is_dir($path)) {
                if ($depth >= self::CLEANUP_MAX_DEPTH) {
                    $this->cleanupNote($report, 'skipped', $root, $path, 'too-deep');
                    $left++;
                    continue;
                }

                $mtime = (int) @filemtime($path); // before we change its contents
                $inside = $this->sweep($root, $path, $depth + 1, $grace, $dryRun, $report);
                $why = null;

                if ($inside === 0 && $now - $mtime < $grace) {
                    $this->cleanupNote($report, 'skipped', $root, $path, 'recently-created');
                } elseif ($inside === 0 && $this->discard($root, $path, null, $dryRun, $why)) {
                    $this->cleanupNote($report, 'removed', $root, $path, 'empty-directory');
                    continue;
                } elseif ($inside === 0) {
                    $this->cleanupNote($report, 'skipped', $root, $path, $why ?? 'not-removable');
                }

                $left++;
                continue;
            }

            $signature = $this->signature($path);

            if ($signature === null) { // vanished: a concurrent cleanup or writer
                continue;
            }

            if (!is_file($path)) {
                $decision = ['skip', 'unrecognised']; // fifo, socket, ...
            } elseif ($name[0] === '.') {
                $decision = ['keep', 'dotfile']; // .gitkeep, .htaccess: not ours
            } elseif ($depth === 0) {
                $decision = ['skip', 'unrecognised']; // FileCache never writes into the root itself
            } else {
                $decision = $this->judge($path, $name, $token, $grace, $now);
            }

            [$verdict, $reason] = $decision;
        
            if ($reason === 'version-file') {
                $versionPath = $path;
                $versionSignature = $signature;
            }

            if ($verdict === 'remove') {
                $why = null;

                if ($this->discard($root, $path, $signature, $dryRun, $why)) {
                    $this->cleanupNote($report, 'removed', $root, $path, $reason);
                    continue;
                }

                $reason = $why ?? 'not-removable';
                $verdict = 'skip';
            }

            if ($verdict === 'keep') {
                $report['kept']++;
            } else {
                $this->cleanupNote($report, 'skipped', $root, $path, $reason);
            }

            $left++;
        }

        // The token only gives meaning to entries. When _version is the only thing left,
        // no valid entry remains in this namespace: remove it so the directory can go too.
        if ($versionPath !== null && $left === 1 && $now - $dirMtime >= $grace) {
            $why = null;

            if ($this->onlyVersionLeft($dir, $dryRun) && $this->discard($root, $versionPath, $versionSignature, $dryRun, $why)) {
                $this->cleanupNote($report, 'removed', $root, $versionPath, 'obsolete-version');
                $report['kept']--; // it was counted as kept above
                $left = 0;
            } elseif ($why !== null) {
                $this->cleanupNote($report, 'skipped', $root, $versionPath, $why);
            }
        }

        return $left;
    }

    /** Last-moment re-listing: a writer may have added an entry or temp file since sweep() looked. */
    private function onlyVersionLeft(string $dir, bool $dryRun): bool {
        if ($dryRun) {
            return true; // nothing was deleted, so a re-listing would still show the old entries
        }

        $names = @scandir($dir);
        return $names !== false && array_diff($names, ['.', '..', self::VERSION_FILE]) === [];
    }

    /**
     * Decide what to do with one regular file inside a namespace directory.
     *
     * @return array{0: 'remove'|'keep'|'skip', 1: string}
     */
    private function judge(string $path, string $name, ?string $token, int $tmpMaxAge, int $now): array {
        if ($name === self::VERSION_FILE) {
            return ['keep', 'version-file'];
        }

        if (preg_match(self::TMP_NAME, $name)) {
            if ($now - (int) @filemtime($path) < $tmpMaxAge) {
                return ['keep', 'recent-tmp']; // a writer is probably mid-flight
            }

            // atomicWrite() holds LOCK_EX while writing: if we can take it, nobody is.
            $handle = @fopen($path, 'r');

            if ($handle === false) {
                return ['skip', 'unreadable'];
            }

            $free = flock($handle, LOCK_EX | LOCK_NB);
            fclose($handle); // also releases the lock (and lets Windows delete the file)

            return $free ? ['remove', 'orphaned-tmp'] : ['skip', 'tmp-in-use'];
        }

        if (!preg_match(self::ENTRY_NAME, $name, $m)) {
            // invalidate() and collectGarbage() already treat any *.json here as cache-owned.
            return str_ends_with($name, '.json') ? ['remove', 'invalid-name'] : ['skip', 'unrecognised'];
        }

        // Unreachable under an old token. Re-read it first: invalidate() may have
        // swapped it after we listed the directory, making this a fresh entry.
        if ($token !== null && $m[1] !== $token) {
            $fresh = $this->readToken(dirname($path));

            if ($fresh !== null && $m[1] !== $fresh) {
                return ['remove', 'stale-version'];
            }
        }

        $raw = @file_get_contents($path);

        if ($raw === false) {
            return ['skip', 'unreadable'];
        }

        $entry = json_decode($raw, true);

        if (!is_array($entry)
            || !is_string($entry['key'] ?? null)
            || !is_numeric($entry['expires'] ?? null)
            || !array_key_exists('value', $entry)
        ) {
            return ['remove', 'corrupted'];
        }

        return (int) $entry['expires'] < $now ? ['remove', 'expired'] : ['keep', 'valid'];
    }

    /**
     * Delete one file (or, with a null $signature, one empty directory) if it still
     * resolves inside the root and is unchanged since it was inspected.
     */
    private function discard(string $root, string $path, ?string $signature, bool $dryRun, ?string &$why): bool {
        $real = realpath($path);

        if ($real === false) {
            $why = 'vanished';
            return false;
        }

        if ($real === $root || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            $why = 'outside-root';
            return false;
        }

        if ($signature !== null && $this->signature($path) !== $signature) {
            $why = 'changed-during-cleanup'; // replaced by an atomic rename in the meantime
            return false;
        }

        if ($dryRun) {
            return true;
        }

        // rmdir() refuses a non-empty directory, so a concurrent write wins safely.
        if (!($signature === null ? @rmdir($path) : @unlink($path)) && file_exists($path)) {
            $why = $signature === null ? 'not-removable' : 'unlink-failed';
            return false;
        }

        return true;
    }

    /** Inode, size and mtime: a rename()d replacement changes the inode. lstat never follows links. */
    private function signature(string $path): ?string {
        clearstatcache(true, $path);
        $stat = @lstat($path);

        return $stat === false ? null : $stat['ino'] . ':' . $stat['size'] . ':' . $stat['mtime'];
    }

    /** @param array<string, mixed> $report */
    private function cleanupNote(array &$report, string $bucket, string $root, string $path, string $reason): void {
        $report[$bucket][] = ['path' => substr($path, strlen($root) + 1), 'reason' => $reason];
    }

    /** Logged once per request so a broken cache folder cannot flood the log. */
    private function report(string $message): void {
        if ($this->reported) {
            return;
        }

        $this->reported = true;
        Logger::error(new \RuntimeException('FileCache: ' . $message));
    }
}