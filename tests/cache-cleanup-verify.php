<?php
declare(strict_types=1);

/**
 * Verifies FileCache::cleanup() inside a throwaway temp directory
 * (it never touches storage/cache).
 *
 *   php bin/cache-cleanup-verify.php
 *
 * Exit code 0 when every check passes. Permission-error checks need a
 * non-root user and are reported as SKIP otherwise.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Support\FileCache;

// Worker mode: hammer the cache from a second process (concurrency test below).
if (($argv[1] ?? '') === '--worker') {
    $cache = new FileCache($argv[2]);
    $churn = ($argv[4] ?? '') === 'churn'; // only ever-expired entries: the namespace keeps becoming obsolete
    $bad = 0;

    for ($i = 0; $i < (int) $argv[3]; $i++) {
        if ($churn) {
            $bad += $cache->remember('churn', 'c' . ($i % 5), -5, static fn () => "v$i") === "v$i" ? 0 : 1;
            continue;
        }

        $k = 'k' . ($i % 20);
        $bad += $cache->remember('hot', $k, 3600, static fn () => "value-$k") === "value-$k" ? 0 : 1;
        $cache->remember('hot', 'exp' . $i, -5, static fn () => 'x'); // expires at once: cleanup fodder
    }

    exit($bad === 0 ? 0 : 1);
}

$total = 0;
$failed = 0;

function check(string $label, bool $ok): void {
    global $total, $failed;
    $total++;
    $failed += $ok ? 0 : 1;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

function skip(string $label): void {
    echo '  SKIP  ' . $label . "\n";
}

function section(string $title): void {
    echo "\n$title\n";
}

function put(string $path, string $contents, int $age = 0): string {
    @mkdir(dirname($path), 0775, true);
    file_put_contents($path, $contents);
    $age > 0 && touch($path, time() - $age);
    return $path;
}

function age(string $path, int $seconds = 7200): void {
    touch($path, time() - $seconds);
}

function token(string $dir): string {
    return trim((string) file_get_contents($dir . '/_version'));
}

function entry(string $dir, string $token, string $key, int $ttl, string $value = 'v'): string {
    return put("$dir/$token-" . sha1($key) . '.json', json_encode(['key' => $key, 'expires' => time() + $ttl, 'value' => $value]));
}

/** @return array<string, string> relative path => reason */
function reasons(array $report, string $bucket): array {
    $out = [];
    foreach ($report[$bucket] as $row) {
        $out[str_replace('\\', '/', $row['path'])] = $row['reason']; // same keys on Windows
    }
    return $out;
}

/** @return list<string> */
function snapshot(string $dir): array {
    $out = [];
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
        $st = lstat($f->getPathname());
        $out[] = $f->getPathname() . '|' . ($f->isLink() ? 'link' : $st['size']) . '|' . $st['mtime'];
    }
    sort($out);
    return $out;
}

function destroy(string $path): void {
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (is_dir($path)) {
        @chmod($path, 0775);
        foreach (scandir($path) ?: [] as $n) {
            $n === '.' || $n === '..' || destroy($path . '/' . $n);
        }
        @rmdir($path);
    }
}

$tmp = sys_get_temp_dir() . '/filecache-verify-' . bin2hex(random_bytes(4));
mkdir($tmp . '/outside', 0775, true);
$root = $tmp . '/cache';
mkdir($root, 0775, true);
$canary = put($tmp . '/outside/canary.txt', 'must survive');

try {
    // -------------------------------------------------------------------
    section('Mixed fixture: expired, corrupted, stale, orphaned, nested, valid, symlinks');
    $cache = new FileCache($root);
    $cache->remember('users', 'valid', 3600, static fn () => ['a' => 1]);
    $cache->remember('users', 'old', -10, static fn () => 1);
    $dir = $root . '/users';
    $t = token($dir);
    $other = $t === 'ffffffffffffffff' ? 'eeeeeeeeeeeeeeee' : 'ffffffffffffffff';

    $validPath = "$dir/$t-" . sha1('valid') . '.json';
    $expired = "$dir/$t-" . sha1('old') . '.json';
    $corrupt = [
        put("$dir/$t-" . sha1('c1') . '.json', '{not json'),
        put("$dir/$t-" . sha1('c2') . '.json', '[1,2]'),
        put("$dir/$t-" . sha1('c3') . '.json', json_encode(['key' => 'c3', 'expires' => time() + 99])), // no value
        put("$dir/$t-" . sha1('c4') . '.json', ''),
    ];
    $badName = put("$dir/random.json", json_encode(['key' => 'r', 'expires' => time() + 99, 'value' => 1]));
    $stale = entry($dir, $other, 'stale', 3600);
    $tmpOld = put("$dir/$t-" . sha1('x') . '.json.deadbeef.tmp', 'partial', 7200);
    $tmpRecent = put("$dir/_version.cafe1234.tmp", 'partial');
    $tmpLocked = put("$dir/$t-" . sha1('y') . '.json.0badf00d.tmp', 'partial', 7200);
    $lock = fopen($tmpLocked, 'r');
    flock($lock, LOCK_EX); // a writer "mid-flight"
    $foreign = [
        put("$dir/notes.txt", 'mine'),
        put("$dir/stray.tmp", 'not an atomicWrite temp file', 7200),
        put("$dir/.gitkeep", ''),
        put("$root/.gitkeep", ''),
        put("$root/readme.txt", 'mine'),
    ];

    put($root . '/a/b/c/.placeholder-removed', '');
    unlink($root . '/a/b/c/.placeholder-removed');
    $nestedExpired = entry($root . '/n1/n2', 'aaaaaaaaaaaaaaaa', 'nested-old', -50);
    $nestedValid = entry($root . '/keep1/keep2', 'aaaaaaaaaaaaaaaa', 'nested-ok', 3600);
    mkdir($root . '/fresh');
    mkdir($root . '/emptyns');
    put($root . '/emptyns/_version', 'bbbbbbbbbbbbbbbb');                // version file and nothing else
    $cache->remember('deadns', 'k', -10, static fn () => 1);            // only an expired entry
    put($root . '/stalens/_version', 'aaaaaaaaaaaaaaaa');
    entry($root . '/stalens', 'bbbbbbbbbbbbbbbb', 'stale-only', 3600);   // only a stale entry
    put($root . '/n3/n4/_version', 'aaaaaaaaaaaaaaaa');                  // nested, version file only
    put($root . '/keep1/keep2/_version', 'aaaaaaaaaaaaaaaa');            // nested, beside a valid entry
    put($root . '/freshver/_version', 'aaaaaaaaaaaaaaaa');               // version only, but brand new
    put($root . '/inflight/_version', 'aaaaaaaaaaaaaaaa');
    put($root . '/inflight/_version.cafe1234.tmp', 'partial');           // a writer is mid-flight
    put($root . '/withgit/_version', 'aaaaaaaaaaaaaaaa');
    put($root . '/withgit/.gitkeep', '');                                // dir must stay for another reason
    foreach (['a/b/c', 'a/b', 'a', 'n1/n2', 'n1', 'keep1/keep2', 'keep1', 'emptyns', 'deadns', 'stalens',
              'n3/n4', 'n3', 'inflight', 'withgit'] as $d) {
        age("$root/$d");
    }

    // Symlinks pointing outside the cache root.
    $victim = put($tmp . '/outside/victim.json', json_encode(['key' => 'v', 'expires' => 1, 'value' => 1]));
    $victimDir = $tmp . '/outside/old-empty';
    mkdir($victimDir);
    age($victimDir);
    $links = [
        $root . '/link-dir' => $tmp . '/outside',
        $root . '/link-empty' => $victimDir,
        "$dir/$t-" . sha1('lnk') . '.json' => $victim,
    ];
    $canLink = true;
    foreach ($links as $link => $target) {
        $canLink = $canLink && @symlink($target, $link);
    }

    $before = snapshot($root);
    $dry = $cache->cleanup(3600, true);
    check('dry run leaves the whole tree untouched', snapshot($root) === $before);
    check('dry run still reports removals', count($dry['removed']) >= 12);

    $report = $cache->cleanup();
    $removed = reasons($report, 'removed');
    $skipped = reasons($report, 'skipped');
    $rel = static fn (string $p): string => substr($p, strlen($root) + 1);

    $dryRemoved = reasons($dry, 'removed');
    ksort($dryRemoved);
    ksort($removed);
    check('dry run and real run remove the same set', $dryRemoved === $removed);

    check('valid entry is kept', is_file($validPath));
    check('expired entry removed (reason: expired)', !is_file($expired) && ($removed[$rel($expired)] ?? '') === 'expired');
    check('corrupted entries removed (bad JSON, wrong shape, no value, empty)',
        count(array_filter($corrupt, 'is_file')) === 0
        && count(array_filter($removed, static fn ($r) => $r === 'corrupted')) === 4);
    check('badly named *.json removed (invalid-name)', !is_file($badName) && ($removed[$rel($badName)] ?? '') === 'invalid-name');
    check('entry under an outdated version token removed (stale-version)', !is_file($stale) && ($removed[$rel($stale)] ?? '') === 'stale-version');
    check('_version file kept and token unchanged', is_file("$dir/_version") && token($dir) === $t);
    check('old orphaned temp file removed', !is_file($tmpOld) && ($removed[$rel($tmpOld)] ?? '') === 'orphaned-tmp');
    check('recent temp file kept (writer may be mid-flight)', is_file($tmpRecent));
    check('locked temp file skipped (tmp-in-use) and kept', is_file($tmpLocked) && ($skipped[$rel($tmpLocked)] ?? '') === 'tmp-in-use');
    check('unknown files / dotfiles never touched', count(array_filter($foreign, 'is_file')) === count($foreign));
    check('empty nested chain a/b/c removed bottom-up', !is_dir("$root/a"));
    check('expired entry in nested dir removed and its dirs pruned', !is_file($nestedExpired) && !is_dir("$root/n1"));
    check('nested dir with valid entry preserved with all parents', is_file($nestedValid) && is_dir("$root/keep1"));
    check('recently created empty dir kept (grace period)', is_dir("$root/fresh"));
    check('dir holding only _version: file AND directory removed', !is_file("$root/emptyns/_version") && !is_dir("$root/emptyns"));
    check('namespace left with only an expired entry: entry, _version and dir removed', !is_dir("$root/deadns"));
    check('namespace left with only a stale entry: entry, _version and dir removed', !is_dir("$root/stalens"));
    check('nested version-only chain n3/n4 removed bottom-up', !is_dir("$root/n3"));
    check('exactly those 4 _version files reported as obsolete-version',
        count(array_filter($removed, static fn ($r) => $r === 'obsolete-version')) === 4);
    check('_version kept beside a live entry (namespace and nested)', is_file("$dir/_version") && is_file("$root/keep1/keep2/_version"));
    check('brand-new version-only dir kept (grace period)', is_file("$root/freshver/_version"));
    check('_version kept while a writer temp file is present', is_file("$root/inflight/_version") && is_file("$root/inflight/_version.cafe1234.tmp"));
    check('_version kept when the dir must stay anyway (.gitkeep)', is_file("$root/withgit/_version") && is_file("$root/withgit/.gitkeep"));
    check('cache root itself never removed', is_dir($root));
    check('users namespace dir preserved', is_dir($dir));

    if ($canLink) {
        check('symlinks left in place', is_link($root . '/link-dir') && is_link($root . '/link-empty'));
        check('symlink targets outside the root untouched',
            is_file($victim) && is_file($canary) && is_dir($victimDir));
        check('symlinks reported as skipped', count(array_filter($skipped, static fn ($r) => $r === 'symlink')) === 3);
    } else {
        skip('symlink checks (symlink() not permitted here)');
    }

    flock($lock, LOCK_UN);
    fclose($lock);

    $again = $cache->cleanup();
    check('second run is idempotent (removes only the unlocked tmp now)',
        count($again['removed']) === 1 && reasons($again, 'removed') === [$rel($tmpLocked) => 'orphaned-tmp']);

    $calls = 0;
    $fresh = new FileCache($root);
    $got = $fresh->remember('users', 'valid', 3600, static function () use (&$calls) { $calls++; return 'recomputed'; });
    check('valid entry still served from cache after cleanup', $got === ['a' => 1] && $calls === 0);
    check('a pruned namespace is recreated transparently on next use',
        $fresh->remember('deadns', 'k', 3600, static fn () => 'new') === 'new' && is_file("$root/deadns/_version"));

    // -------------------------------------------------------------------
    section('Thresholds and root safety');

    $r2 = $tmp . '/cache2';
    mkdir($r2);
    put("$r2/ns/_version", 'cccccccccccccccc');
    $young = put("$r2/ns/cccccccccccccccc-" . sha1('q') . '.json.12345678.tmp', 'x');
    mkdir("$r2/emptyfresh");
    $c2 = new FileCache($r2 . '/');
    $c2->cleanup();
    check('trailing slash on root is fine; young tmp and empty dir kept by defaults', is_file($young) && is_dir("$r2/emptyfresh"));
    $c2->cleanup(0);
    check('tmpMaxAge=0 removes them (threshold is configurable)', !is_file($young) && !is_dir("$r2/emptyfresh"));
    check('namespace holding only _version is pruned; root survives', is_dir($r2) && !is_dir("$r2/ns"));

    $r3 = $tmp . '/cache3';
    mkdir($r3);
    mkdir("$r3/only-empty");
    age("$r3/only-empty");
    (new FileCache($r3))->cleanup();
    check('root never deleted even when completely emptied', is_dir($r3) && !is_dir("$r3/only-empty"));

    foreach (['missing root' => $tmp . '/nope', 'root is a file' => $canary] as $label => $bad) {
        try {
            (new FileCache($bad))->cleanup();
            check("$label throws", false);
        } catch (RuntimeException $e) {
            check("$label throws RuntimeException", true);
        }
    }

    foreach (['empty base dir' => '', 'filesystem root' => '/'] as $label => $bad) {
        try {
            (new FileCache($bad))->cleanup(3600, true); // dry run: safe even if the guard were broken
            check("$label refused", false);
        } catch (RuntimeException $e) {
            check("$label refused", true);
        }
    }

    if (@symlink($r3, $tmp . '/rootlink')) {
        mkdir("$r3/viaroot");
        age("$r3/viaroot");
        (new FileCache($tmp . '/rootlink'))->cleanup();
        check('configured root that is itself a symlink resolves and works', !is_dir("$r3/viaroot") && is_link($tmp . '/rootlink'));
    } else {
        skip('symlinked-root check');
    }

    // -------------------------------------------------------------------
    section('Filesystem errors (need a non-root user)');

    if (DIRECTORY_SEPARATOR === '\\' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
        skip('permission checks: Windows and root do not enforce POSIX file permissions');
    } else {
        $r4 = $tmp . '/cache4';
        $ro = "$r4/readonly";
        entry($ro, 'dddddddddddddddd', 'ro', -50);
        chmod($ro, 0555); // entry cannot be unlinked
        $locked = "$r4/locked";
        mkdir($locked);
        entry($locked, 'dddddddddddddddd', 'lk', -50);
        chmod($locked, 0000); // directory cannot be listed
        $unreadable = entry("$r4/plain", 'dddddddddddddddd', 'un', 3600);
        chmod($unreadable, 0000); // file cannot be read
        $okExpired = entry("$r4/plain", 'dddddddddddddddd', 'fine', -50);
        put("$r4/ro-version/_version", 'dddddddddddddddd');
        age("$r4/ro-version");
        chmod("$r4/ro-version", 0555); // _version cannot be unlinked

        try {
            $rep = (new FileCache($r4))->cleanup();
            $sk = reasons($rep, 'skipped');
            check('cleanup does not throw on permission errors', true);
            check('undeletable entry skipped as unlink-failed and kept', in_array('unlink-failed', $sk, true) && is_file("$ro/dddddddddddddddd-" . sha1('ro') . '.json'));
            check('unlistable directory skipped and kept', ($sk['locked'] ?? '') === 'unreadable-directory' && is_dir($locked));
            check('unreadable entry skipped, not deleted', ($sk['plain/dddddddddddddddd-' . sha1('un') . '.json'] ?? '') === 'unreadable');
            check('other files in the same run are still cleaned', !is_file($okExpired));
            check('undeletable _version skipped as unlink-failed; file and dir kept',
                ($sk['ro-version/_version'] ?? '') === 'unlink-failed' && is_file("$r4/ro-version/_version"));
            check('directories with leftovers are not pruned', is_dir($ro) && is_dir("$r4/plain"));
        } catch (Throwable $e) {
            check('cleanup does not throw on permission errors: ' . $e->getMessage(), false);
        }
    }

    // -------------------------------------------------------------------
    section('Concurrent writers while cleanup runs');

    $r5 = $tmp . '/cache5';
    mkdir($r5);
    $workers = [];
    $pipes = [];
    for ($i = 0; $i < 3; $i++) {
        $workers[$i] = proc_open([PHP_BINARY, __FILE__, '--worker', $r5, '400'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }

    $runs = 0;
    $removedTotal = 0;
    $threw = null;
    $deadline = microtime(true) + 20;

    do {
        try {
            $rep = (new FileCache($r5))->cleanup();
            $runs++;
            $removedTotal += count($rep['removed']);
        } catch (Throwable $e) {
            $threw = $e->getMessage();
            break;
        }
        $running = array_filter($workers, static fn ($w) => proc_get_status($w)['running']);
    } while ($running !== [] && microtime(true) < $deadline);

    $codes = [];
    foreach ($workers as $i => $w) {
        stream_get_contents($pipes[$i][1]);
        stream_get_contents($pipes[$i][2]);
        $codes[] = proc_close($w);
    }

    check("cleanup ran $runs times alongside 3 writers without throwing", $threw === null && $runs > 0);
    check("cleanup removed $removedTotal expired entries while they were being written", $removedTotal > 0);
    check('every worker saw correct values (exit 0)', $codes === [0, 0, 0]);

    (new FileCache($r5))->cleanup();
    $hot = array_filter(scandir($r5 . '/hot') ?: [], static fn ($n) => $n !== '.' && $n !== '..' && $n !== '_version');
    $left = 0;
    foreach ($hot as $n) {
        $e = json_decode((string) file_get_contents($r5 . '/hot/' . $n), true);
        $left += is_array($e) && $e['expires'] >= time() ? 0 : 1;
    }
    check('after a final run only live entries remain (' . count($hot) . ' files)', $left === 0 && count($hot) === 20);
    $calls = 0;
    $res = (new FileCache($r5))->remember('hot', 'k3', 3600, static function () use (&$calls) { $calls++; return 'x'; });
    check('live entries written during the race are still served', $res === 'value-k3' && $calls === 0);
    // -------------------------------------------------------------------
    section('Aggressive cleanup (0 s thresholds) while writers keep recreating a namespace');

    $r6 = $tmp . '/cache6';
    mkdir($r6);
    $workers = [];
    $pipes = [];
    for ($i = 0; $i < 2; $i++) {
        $workers[$i] = proc_open([PHP_BINARY, __FILE__, '--worker', $r6, '6000', 'churn'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i]);
    }

    $runs = 0;
    $versionsRemoved = 0;
    $threw = null;
    $deadline = microtime(true) + 20;

    do {
        try {
            $rep = (new FileCache($r6))->cleanup(0);
            $runs++;
            $versionsRemoved += count(array_filter(reasons($rep, 'removed'), static fn ($r) => $r === 'obsolete-version'));
        } catch (Throwable $e) {
            $threw = $e->getMessage();
            break;
        }
        $running = array_filter($workers, static fn ($w) => proc_get_status($w)['running']);
    } while ($running !== [] && microtime(true) < $deadline);

    $codes = [];
    foreach ($workers as $i => $w) {
        stream_get_contents($pipes[$i][1]);
        stream_get_contents($pipes[$i][2]);
        $codes[] = proc_close($w);
    }

    // Overlap is a microsecond race, so the number of mid-race removals is informational only.
    check("cleanup(0) ran $runs times (removing $versionsRemoved _version files mid-race) without throwing", $threw === null && $runs > 0);
    check('writers kept getting correct values while their namespace was pruned underneath them', $codes === [0, 0]);
    (new FileCache($r6))->cleanup(0);
    check('after the writers stop everything is pruned; only the root remains', scandir($r6) === ['.', '..']);
} finally {
    destroy($tmp);
}

echo "\n" . ($total - $failed) . "/$total checks passed" . ($failed ? ", $failed FAILED" : '') . "\n";
exit($failed === 0 ? 0 : 1);