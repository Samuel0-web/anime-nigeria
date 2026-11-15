<?php
/**
 * Exercises BugReportService against the real database, then removes everything it created.
 * Screenshots are written to a temporary folder, never to storage/.
 *
 *   php bin/bug-reports-verify.php <member-username>
 */
require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Services\BugReportService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

$username = $argv[1] ?? '';

if ($username === '') {
    fwrite(STDERR, "Usage: php bin/bug-reports-verify.php <member-username>\n");
    exit(1);
}

$pass = $fail = 0;
$check = static function (bool $ok, string $label) use (&$pass, &$fail): void {
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $label . "\n";
};

$db = Database::connection();
$find = $db->prepare('SELECT * FROM users WHERE username = :u AND deleted_at IS NULL AND banned_at IS NULL LIMIT 1');
$find->execute([':u' => $username]);
$user = $find->fetch(PDO::FETCH_ASSOC);

if ($user === false) {
    fwrite(STDERR, "No active user named {$username}.\n");
    exit(1);
}

echo "Description\n";
$desc = static function (mixed $v): array {
    $errors = [];
    $text = BugReportService::cleanDescription($v, $errors);

    return [$text, $errors];
};
$check($desc('short')[1] !== [], 'too short is rejected');
$check($desc("   \n  ")[1] !== [], 'whitespace only is rejected');
$check($desc('aaaaaaaaaaaaaaaa')[1] !== [], 'one repeated character is rejected');
$check($desc('The page goes blank after I sign in.')[1] === [], 'a real description is accepted');
$check($desc(str_repeat('word ', 700))[1] !== [], 'over 3,000 characters is rejected');
$check($desc("Broken \xB1\xB2 text here")[1] !== [], 'invalid UTF-8 is rejected');
$cleaned = $desc("Crash\x00 on tap 👍")[0];
$check(!str_contains($cleaned, "\x00") && str_contains($cleaned, '👍'), 'control characters removed, emoji kept');

echo "\nReported page\n";
$page = static function (mixed $v): array {
    $errors = [];
    $value = BugReportService::cleanPage($v, $errors);

    return [$value, $errors];
};
$check($page('')[0] === null && $page('')[1] === [], 'an empty page is allowed');
$check($page(str_repeat('a', 501))[1] !== [], 'an over-long page is rejected');
$check($page("/member/pro\x00file")[0] === '/member/profile', 'control characters removed from the page');

echo "\nBrowser diagnostics\n";
$ctx = BugReportService::parseContext(json_encode([
    'viewport' => ['width' => 390, 'height' => 844], 'screen' => ['width' => 99999, 'height' => 900],
    'pixelRatio' => 3, 'language' => 'en-GB', 'timezone' => 'Africa/Lagos', 'touchPoints' => 5,
    'accountId' => 1, 'ip' => '1.2.3.4', 'username' => 'someone-else', 'timestamp' => '2001-01-01',
]));
$check($ctx['viewport_width'] === 390 && $ctx['viewport_height'] === 844 && $ctx['pixel_ratio'] === 3.0
    && $ctx['language'] === 'en-GB' && $ctx['timezone'] === 'Africa/Lagos' && $ctx['touch_points'] === 5,
    'valid values are kept');
$check($ctx['screen_width'] === null, 'an out-of-range value is dropped');
$check(array_keys($ctx) === ['viewport_width', 'viewport_height', 'screen_width', 'screen_height',
    'pixel_ratio', 'language', 'timezone', 'touch_points'], 'only the fixed fields come out (account, IP, name, time ignored)');
$check(BugReportService::parseContext(json_encode(['language' => '<script>']))['language'] === null, 'a hostile language is dropped');
$check(BugReportService::parseContext('{not json')['viewport_width'] === null, 'invalid JSON gives empty diagnostics');

echo "\nSubmission\n";
$tmp = sys_get_temp_dir() . '/akd-bug-verify-' . bin2hex(random_bytes(4));
mkdir($tmp, 0775, true);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$make = static function (string $name, string $bytes) use ($tmp): array {
    $path = $tmp . '/' . bin2hex(random_bytes(4)) . '-' . $name;
    file_put_contents($path, $bytes);

    return ['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
};
$asFiles = static fn (array $list): array => ['images' => [
    'name' => array_column($list, 'name'), 'tmp_name' => array_column($list, 'tmp_name'),
    'error' => array_column($list, 'error'), 'size' => array_column($list, 'size'),
]];

$service = new BugReportService($db, static fn (string $from, string $to): bool => copy($from, $to), $tmp . '/private');
$observed = ['ip' => '203.0.113.7', 'user_agent' => 'verify-script/1.0', 'device' => ['device_type' => 'smartphone',
    'brand' => 'Test', 'model' => 'T1', 'os' => 'Android', 'os_version' => '14', 'browser' => 'Chrome',
    'browser_version' => '120', 'is_bot' => false]];
$input = ['description' => 'The page goes blank after I sign in.', 'page' => '/member/profile',
    'context' => json_encode(['viewport' => ['width' => 390, 'height' => 844], 'accountId' => 1,
        'ip' => '1.2.3.4', 'username' => 'someone-else'])];
$reportId = 0;

try {
    $r = $service->submit($user, $input, $asFiles([$make('a.png', $png), $make('b.png', $png), $make('c.png', $png)]), $observed);
    $check($r['success'] === false && isset($r['errors']['images']), 'three screenshots are rejected');

    $r = $service->submit($user, $input, $asFiles([$make('fake.png', '<?php echo 1;')]), $observed);
    $check($r['success'] === false && isset($r['errors']['images']), 'a non-image renamed .png is rejected');

    $r = $service->submit($user, ['description' => 'x'], [], $observed);
    $check($r['success'] === false && isset($r['errors']['description']), 'an invalid description is rejected with a field error');

    $r = $service->submit($user, $input, $asFiles([$make('a.png', $png), $make('b.png', $png)]), $observed);
    $check($r['success'] === true, 'a valid report with two screenshots is accepted');
    $reportId = (int) ($r['id'] ?? 0);

    $row = $db->query('SELECT * FROM bug_reports WHERE id = ' . $reportId)->fetch(PDO::FETCH_ASSOC);
    $check($row !== false && (int) $row['user_id'] === (int) $user['id'] && $row['reporter_username'] === $user['username'],
        'the reporter is the session user, not the form');
    $check($row['ip_address'] === '203.0.113.7' && $row['user_agent'] === 'verify-script/1.0',
        'IP and user agent are the server-observed values');
    $check($row['browser'] === 'Chrome' && $row['os'] === 'Android' && (int) $row['viewport_width'] === 390,
        'device comes from the server, the viewport from the browser');
    $check($row['status'] === 'new' && $row['close_reason'] === null && $row['reported_page'] === '/member/profile',
        'a new report starts as New with the page the member named');

    $files = $db->query('SELECT * FROM bug_report_attachments WHERE report_id = ' . $reportId . ' ORDER BY sort_order')->fetchAll(PDO::FETCH_ASSOC);
    $check(count($files) === 2, 'both screenshots have attachment rows');
    $allOnDisk = $files !== [];

    foreach ($files as $f) {
        $allOnDisk = $allOnDisk && is_file($tmp . '/private/' . $f['storage_name'])
            && preg_match('/^[a-f0-9]{32}\.(png|jpg|webp)$/', $f['storage_name']) === 1 && $f['mime_type'] === 'image/png';
    }

    $check($allOnDisk, 'stored files exist under random server-generated names');
} finally {
    if ($reportId > 0) {
        $db->exec('DELETE FROM bug_reports WHERE id = ' . $reportId); // attachments cascade
    }

    foreach (array_merge(glob($tmp . '/private/*') ?: [], glob($tmp . '/*') ?: []) as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }

    @rmdir($tmp . '/private');
    @rmdir($tmp);
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail > 0 ? 1 : 0);