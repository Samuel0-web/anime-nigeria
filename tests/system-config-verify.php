<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Models\SystemSetting;
use App\Models\User;
use App\Security\SecretBox;
use App\Services\SystemConfigService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

if (!SecretBox::isConfigured()) {
    fwrite(STDERR, "APP_KEY is missing or invalid. Set it in .env first.\n");
    exit(1);
}

$passed = 0;
$failed = 0;
$check = function (string $name, bool $ok) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL;
};
$throws = function (callable $fn): bool {
    try { $fn(); return false; } catch (\Throwable) { return true; }
};

echo "SecretBox\n";
$box = new SecretBox(base64_encode(random_bytes(32)));
$cipher = $box->encrypt('s3cret-value', 'ctx:a');
$check('round trip', $box->decrypt($cipher, 'ctx:a') === 's3cret-value');
$check('ciphertext hides the value', !str_contains($cipher, 's3cret-value'));
$check('same value encrypts differently each time', $box->encrypt('s3cret-value', 'ctx:a') !== $cipher);
$check('bound to its context', $throws(fn () => $box->decrypt($cipher, 'ctx:b')));
$check('tampering is detected', $throws(fn () => $box->decrypt(substr($cipher, 0, -2) . 'AA', 'ctx:a')));
$check('another key cannot read it', $throws(fn () => (new SecretBox(base64_encode(random_bytes(32))))->decrypt($cipher, 'ctx:a')));
$check('empty key is refused', $throws(fn () => new SecretBox('')));
$check('short key is refused', $throws(fn () => new SecretBox(base64_encode('too short'))));

echo "Validation\n";
$db = Database::connection();
$settings = new SystemSetting($db);
$service = new SystemConfigService($settings, new User($db));
$bad = $service->validateSmtp(['host' => '', 'port' => '99999', 'encryption' => 'x', 'from_name' => '', 'from_address' => 'nope']);
$check('rejects bad host, port, encryption, name and email',
    isset($bad['errors']['host'], $bad['errors']['port'], $bad['errors']['encryption'],
        $bad['errors']['from_name'], $bad['errors']['from_address']) && $bad['config'] === null
);
$check('rejects a host with a path', isset($service->validateSmtp([
    'host' => 'evil.example/../x', 'port' => '587', 'encryption' => 'tls',
    'from_name' => 'A', 'from_address' => 'a@example.com',
])['errors']['host']));

echo "Storage and redaction (rolled back)\n";
$db->beginTransaction();

try {
    $secret = SecretBox::make()->encrypt('Sup3r-secret-pass', 'system_settings:smtp');
    $json = json_encode(['host' => 'smtp.example.com', 'port' => 587, 'encryption' => 'tls',
        'username' => 'mailer', 'from_name' => 'Anime Nigeria', 'from_address' => 'no-reply@example.com',
        'verified_at' => gmdate('Y-m-d\TH:i:s\Z')]);
    $settings->save('smtp', $json, $secret, null);

    $view = $service->smtpView();
    $check('view is the database override', $view['source'] === 'database' && $view['status'] === 'configured');
    $check('view never contains the password', !str_contains(json_encode($view), 'Sup3r-secret-pass')
        && !array_key_exists('password', $view) && $view['password_set'] === true);

    $effective = $service->smtpEffective();
    $check('effective config decrypts the password', $effective['password'] === 'Sup3r-secret-pass'
        && $effective['host'] === 'smtp.example.com');
    $check('the secret cannot be read as another section',
        $throws(fn () => SecretBox::make()->decrypt($secret, 'system_settings:google_oauth')));

    $settings->save('smtp', $json, 'v1:corrupt', null);
    $check('an unreadable override is reported, not silently replaced',
        $service->smtpView()['status'] === 'unreadable' && $throws(fn () => $service->smtpEffective()));
} finally {
    $db->rollBack();
}

echo str_repeat('-', 40) . PHP_EOL . "Passed: {$passed}  Failed: {$failed}" . PHP_EOL;
exit($failed === 0 ? 0 : 1);