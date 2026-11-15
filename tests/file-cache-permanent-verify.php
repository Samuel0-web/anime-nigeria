<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';

Dotenv\Dotenv::createImmutable(__DIR__ . '/..')->safeLoad();

define('ROOT_PATH', dirname(__DIR__));
define('PUBLIC_PATH', ROOT_PATH . '/public');
define('STORAGE_PATH', ROOT_PATH . '/storage');

use App\Support\FileCache;

$pass = 0;
$fail = 0;

$check = function (string $name, bool $ok) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    fwrite($ok ? STDOUT : STDERR, ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL);
};

$removeTree = static function (string $dir) use (&$removeTree): void {
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }

        $path = $dir . DIRECTORY_SEPARATOR . $name;
        is_dir($path) && !is_link($path) ? $removeTree($path) : @unlink($path);
    }

    @rmdir($dir);
};

$base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'anaa-fc-' . bin2hex(random_bytes(4));
mkdir($base, 0775, true);

$cache = new FileCache($base);
$calls = 0;
$compute = function () use (&$calls): array {
    $calls++;
    return ['winner' => 'x'];
};

// ---- Guard and basic behaviour ------------------------------------------------------------
try {
    $cache->rememberPermanent('plain', 'k', static fn () => 1);
    $threw = false;
} catch (\InvalidArgumentException) {
    $threw = true;
}

$check("rejects a namespace without the 'perm-' prefix", $threw);

$first = $cache->rememberPermanent('perm-winners', 'edition:1', $compute);
$second = (new FileCache($base))->rememberPermanent('perm-winners', 'edition:1', $compute);
$check('computes once, then a fresh instance is served from the file', $calls === 1 && $first === $second);

$files = glob($base . '/perm-winners/*.json') ?: [];
$entry = $files ? json_decode((string) file_get_contents($files[0]), true) : null;
$check('the stored expiry is decades away',
    is_array($entry) && (int) $entry['expires'] > time() + 50 * 365 * 86400);

// ---- Survives the 24-hour sweep (with a control proving the sweep really runs) --------------
touch($files[0], time() - 3 * 86400);

for ($i = 0; $i < 500; $i++) {
    $cache->rememberPermanent('perm-winners', 'filler:' . $i, static fn () => $i);
}

(new FileCache($base))->rememberPermanent('perm-winners', 'edition:1', $compute);
$check('survives 500 writes with a 3-day-old file', $calls === 1 && is_file($files[0]));

$cache->remember('plain', 'old', 3600, static fn () => 'v');
$plain = (glob($base . '/plain/*.json') ?: [''])[0];
touch($plain, time() - 3 * 86400);

for ($i = 0; $i < 500; $i++) {
    $cache->remember('plain', 'filler:' . $i, 3600, static fn () => $i);
}

$check('control: the same sweep removes an old ordinary entry', $plain !== '' && !is_file($plain));

// ---- invalidate() and cleanup() -------------------------------------------------------------
try {
    $cache->invalidate('perm-winners');
    $threw = false;
} catch (\LogicException) {
    $threw = true;
}

(new FileCache($base))->rememberPermanent('perm-winners', 'edition:1', $compute);
$check('invalidate() refuses and leaves the entry in place', $threw && is_file($files[0]) && $calls === 1);

(new FileCache($base))->cleanup(0);
(new FileCache($base))->rememberPermanent('perm-winners', 'edition:1', $compute);
$check('cleanup() keeps the permanent entry', is_file($files[0]) && $calls === 1);

// ---- Regression: ordinary namespaces behave as before ---------------------------------------
$n = 0;
$counter = static function () use (&$n): int {
    return ++$n;
};

$cache->remember('ordinary', 'k', 60, $counter);
$cache->remember('ordinary', 'k', 60, $counter);
$cache->invalidate('ordinary');
$cache->remember('ordinary', 'k', 60, $counter);
$check('ordinary remember() and invalidate() are unchanged', $n === 2);

// ---- Documented failure mode: lost _version means rebuild from the database snapshot ---------
@unlink($base . '/perm-winners/_version');
(new FileCache($base))->rememberPermanent('perm-winners', 'edition:1', $compute);
$check('a lost _version file makes the entry unreachable, so the callback rebuilds it', $calls === 2);

// ---- Unusable directory degrades to compute-only --------------------------------------------
$blocker = tempnam(sys_get_temp_dir(), 'anaa-fc-file');
$broken = new FileCache($blocker . DIRECTORY_SEPARATOR . 'nope');
$x = 0;
$bump = static function () use (&$x): int {
    return ++$x;
};
$a = $broken->rememberPermanent('perm-winners', 'k', $bump);
$b = $broken->rememberPermanent('perm-winners', 'k', $bump);
$check('an unusable cache directory computes every time and does not throw', $x === 2 && $a === 1 && $b === 2);
@unlink($blocker);

$removeTree($base);

echo PHP_EOL . "Passed: {$pass}, Failed: {$fail}" . PHP_EOL;
exit($fail === 0 ? 0 : 1);