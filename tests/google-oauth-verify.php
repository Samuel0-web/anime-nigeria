<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Auth\GoogleClient;
use App\Database\Database;
use App\Models\SystemSetting;
use App\Models\User;
use App\Security\SecretBox;
use App\Services\StepUpService;
use App\Services\SystemConfigService;

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }

if (!SecretBox::isConfigured()) {
    fwrite(STDERR, "APP_KEY is missing or invalid.\n");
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

$keep = [];
foreach (['GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI'] as $key) {
    $keep[$key] = $_ENV[$key] ?? null;
}
$setEnv = function (string $id, string $secret, string $redirect) {
    $_ENV['GOOGLE_CLIENT_ID'] = $id;
    $_ENV['GOOGLE_CLIENT_SECRET'] = $secret;
    $_ENV['GOOGLE_REDIRECT_URI'] = $redirect;
};

$db = Database::connection();
$settings = new SystemSetting($db);
$service = new SystemConfigService($settings, new User($db));
$goodId = '123456789012-abcdefghijklmnop.apps.googleusercontent.com';
$otherId = '999999999999-zyxwvutsrqponmlk.apps.googleusercontent.com';
$secret = 'GOCSPX-Test-Secret-Value-1234567';

$db->beginTransaction();

try {
    $db->exec("DELETE FROM system_settings WHERE section = 'google_oauth'");

    echo "Environment and redirect\n";
    $setEnv('', '', '');
    $check('nothing configured: effective config throws', $throws(fn () => $service->googleOAuthEffective()));
    $check('nothing configured: view says not_configured', $service->googleOAuthView()['status'] === 'not_configured');
    $check('redirect is derived from APP_URL by default', $service->googleOAuthView()['redirect_from'] === 'derived'
        && str_ends_with($service->googleOAuthView()['redirect_uri'], '/auth/google/callback'));

    $setEnv($goodId, $secret, 'https://elsewhere.example.test/callback');
    $env = $service->googleOAuthEffective();
    $check('environment credentials are used with no override', $env['client_id'] === $goodId && $env['client_secret'] === $secret);
    $check('an unusual redirect URI is flagged', $service->googleOAuthView()['redirect_warning'] === true);

    echo "Validation\n";
    $check('a malformed client ID is rejected', isset($service->validateGoogle(['client_id' => 'nope', 'client_secret' => $secret])['errors']['client_id']));
    $check('a short secret is rejected', isset($service->validateGoogle(['client_id' => $goodId, 'client_secret' => 'short'])['errors']['client_secret']));
    $check('a blank secret keeps the current one for the same client ID',
        ($service->validateGoogle(['client_id' => $goodId, 'client_secret' => ''])['config']['client_secret'] ?? null) === $secret);
    $check('a blank secret is refused for a different client ID',
        isset($service->validateGoogle(['client_id' => $otherId, 'client_secret' => ''])['errors']['client_secret']));

    echo "Storage and redaction\n";
    $box = SecretBox::make();
    $settings->save('google_oauth', json_encode(['client_id' => $otherId, 'verified_at' => gmdate('Y-m-d\TH:i:s\Z')]),
        $box->encrypt('GOCSPX-Override-Secret-9876', 'system_settings:google_oauth'), null);

    $effective = $service->googleOAuthEffective();
    $check('a saved override wins over the environment', $effective['client_id'] === $otherId
        && $effective['client_secret'] === 'GOCSPX-Override-Secret-9876');

    $view = $service->googleOAuthView();
    $check('the view never contains a secret', !str_contains(json_encode($view), 'GOCSPX') && !array_key_exists('client_secret', $view)
        && $view['secret_set'] === true && $view['source'] === 'database');
    $check('the saved secret is encrypted at rest',
        !str_contains((string) $settings->find('google_oauth')['secret'], 'GOCSPX'));
    $check('the secret cannot be read as another section',
        $throws(fn () => $box->decrypt((string) $settings->find('google_oauth')['secret'], 'system_settings:smtp')));

    $url = (new GoogleClient())->getAuthorizationUrl('state');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $check('GoogleClient uses the saved override', ($query['client_id'] ?? '') === $otherId);

    $settings->save('google_oauth', json_encode(['client_id' => $otherId]), 'v1:corrupt', null);
    $check('an unreadable override is reported, not silently replaced',
        $service->googleOAuthView()['status'] === 'unreadable' && $throws(fn () => $service->googleOAuthEffective())
        && $throws(fn () => new GoogleClient()));

    echo "Step-up scopes\n";
    $step = new StepUpService($db, new App\Mail\Mail(new class implements App\Mail\Mailer {
        public function send(string $to, string $subject, string $html, ?string $text = null): bool { return true; }
    }, 'http://localhost'));
    $check('google_oauth scopes exist and are admin-only',
        $step->scope('google_oauth.update', ['role' => 'admin']) !== null
        && $step->scope('google_oauth.reset', ['role' => 'admin']) !== null
        && $step->scope('google_oauth.update', ['role' => 'moderator']) === null);
} finally {
    $db->rollBack();

    foreach ($keep as $key => $value) {
        $value === null ? $_ENV[$key] = '' : $_ENV[$key] = $value;
    }
}

echo str_repeat('-', 40) . PHP_EOL . "Passed: {$passed}  Failed: {$failed}" . PHP_EOL;
exit($failed === 0 ? 0 : 1);