<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Mail\Mail;
use App\Mail\Mailer;
use App\Models\User;
use App\Security\SecretBox;
use App\Services\AuditService;
use App\Services\RateLimiter;
use App\Services\StepUpService;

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

$mailbox = new class implements Mailer {
    public ?string $last = null;
    public function send(string $to, string $subject, string $html, ?string $text = null): bool {
        $this->last = $html;
        return true;
    }
};
$lastCode = function () use ($mailbox): string {
    preg_match('/letter-spacing:10px;[^>]*>(\d{6})</', (string) $mailbox->last, $m);
    return $m[1] ?? '';
};

$db = Database::connection();
$service = new StepUpService($db, new Mail($mailbox, 'http://localhost'));
$users = new User($db);
$suffix = bin2hex(random_bytes(4));
$session = 900001;
$scope = 'smtp.update';

$make = function (string $kind, ?string $password) use ($db, $suffix): array {
    $stmt = $db->prepare("INSERT INTO users (fullname, username, email, password, auth_provider, role, email_verified_at)
        VALUES (:n, :u, :e, :p, :a, 'admin', NOW())");
    $stmt->execute([':n' => 'step-up-verify', ':u' => "sv_{$kind}_{$suffix}", ':e' => "sv-{$kind}-{$suffix}@example.test",
        ':p' => $password, ':a' => $password === null ? 'google' : 'local']);

    return ['id' => (int) $db->lastInsertId()];
};
$reload = fn (int $id): array => $users->findById($id);

$ids = [];

try {
    $g = $make('google', null);
    $l = $make('local', password_hash('Correct-Horse-9!', PASSWORD_DEFAULT));
    $ids = [$g['id'], $l['id']];
    $google = $reload($g['id']);
    $local = $reload($l['id']);
    $limiter = new RateLimiter($db, $google['id']);
    $reset = function () use ($db, $google, $limiter): void {
        $db->prepare("UPDATE step_up_challenges SET last_sent_at = NOW() - INTERVAL 120 SECOND WHERE user_id = ?")->execute([$google['id']]);
        $limiter->clear('step_up_issue');
        $limiter->clear('step_up_verify');
    };

    echo "Method selection (server side)\n";
    $check('google-only account gets an email code', $service->methodFor($google)['method'] === 'email_code');
    $check('local account uses its password', $service->methodFor($local)['method'] === 'password');
    $check('no password and no verified email fails closed',
        $service->methodFor(['password' => null, 'email' => 'x@example.test', 'email_verified_at' => null])['method'] === 'unavailable');
    $check('moderator cannot use an admin scope', $service->scope($scope, ['role' => 'moderator']) === null);
    $check('unknown scope is refused', $service->scope('nope.nope', $google) === null);

    echo "Email code\n";
    $issued = $service->issue($google, $session, $scope);
    $code = $lastCode();
    $check('code issued and emailed', $issued['ok'] && preg_match('/^\d{6}$/', $code) === 1);
    $stored = (string) $db->query("SELECT code_hash FROM step_up_challenges WHERE user_id = {$google['id']} ORDER BY id DESC LIMIT 1")->fetchColumn();
    $check('only a keyed hash is stored, never the code', strlen($stored) === 64 && !str_contains($stored, $code));
    $check('immediate resend is refused (cooldown)', ($service->issue($google, $session, $scope)['status'] ?? 0) === 429);

    $wrong = $service->verifyEmailCode($google, $session, $scope, $code === '000000' ? '111111' : '000000');
    $check('wrong code fails generically with attempts left', !$wrong['ok'] && $wrong['challenge']['attempts_left'] === 4);
    $check('non-numeric input is rejected without using an attempt',
        !$service->verifyEmailCode($google, $session, $scope, 'abcdef')['ok']
        && $service->verifyEmailCode($google, $session, $scope, 'abc')['challenge']['attempts_left'] === 4);

    $ok = $service->verifyEmailCode($google, $session, $scope, $code);
    $check('correct code returns a grant token', $ok['ok'] && preg_match('/^[a-f0-9]{64}$/', $ok['token']) === 1);
    $check('the code cannot be used twice', !$service->verifyEmailCode($google, $session, $scope, $code)['ok']);

    $token = $ok['token'];
    $check('grant is refused for another scope', $service->claim($google['id'], $session, 'maintenance.update', $token) === null);
    $check('grant is refused for another session', $service->claim($google['id'], $session + 1, $scope, $token) === null);
    $check('grant is refused for another user', $service->claim($local['id'], $session, $scope, $token) === null);
    $check('a malformed token is refused', $service->claim($google['id'], $session, $scope, 'not-a-token') === null);

    $grant = $service->claim($google['id'], $session, $scope, $token);
    $check('the right user, session and scope can claim', $grant !== null);
    $check('first consume wins', $grant !== null && $service->consume($grant) === true);
    $check('second consume loses (replay)', $grant !== null && $service->consume($grant) === false);
    $check('a consumed grant cannot be claimed again', $service->claim($google['id'], $session, $scope, $token) === null);

    echo "Replacement, expiry, attempts, leading zeros\n";
    $reset();
    $service->issue($google, $session, $scope);
    $first = $lastCode();
    $reset();
    $service->issue($google, $session, $scope);
    $second = $lastCode();
    $check('a replacement code invalidates the previous one',
        ($first === $second) || !$service->verifyEmailCode($google, $session, $scope, $first)['ok']);

    $reset();
    $service->issue($google, $session, $scope);
    $db->prepare("UPDATE step_up_challenges SET expires_at = NOW() - INTERVAL 1 SECOND WHERE user_id = ? AND verified_at IS NULL")->execute([$google['id']]);
    $check('an expired code is refused', !$service->verifyEmailCode($google, $session, $scope, $lastCode())['ok']);

    $reset();
    $service->issue($google, $session, $scope);
    $real = $lastCode();
    $bad = $real === '999999' ? '999998' : '999999';

    for ($i = 0; $i < 5; $i++) {
        $service->verifyEmailCode($google, $session, $scope, $bad);
    }

    $check('after 5 wrong guesses even the right code is refused', !$service->verifyEmailCode($google, $session, $scope, $real)['ok']);

    $reset();
    $service->issue($google, $session, $scope);
    $nonce = (string) $db->query("SELECT nonce FROM step_up_challenges WHERE user_id = {$google['id']} AND verified_at IS NULL AND invalidated_at IS NULL ORDER BY id DESC LIMIT 1")->fetchColumn();
    $db->prepare("UPDATE step_up_challenges SET code_hash = ? WHERE user_id = ? AND verified_at IS NULL AND invalidated_at IS NULL")
        ->execute([SecretBox::make()->mac('000123', 'step-up-code|' . $nonce), $google['id']]);
    $check('a code with leading zeros verifies', $service->verifyEmailCode($google, $session, $scope, '000123')['ok']);

    echo "Rate limits\n";
    $limiter->clear('step_up_issue');
    $blocked = false;

    for ($i = 0; $i < 7; $i++) {
        $db->prepare("UPDATE step_up_challenges SET last_sent_at = NOW() - INTERVAL 120 SECOND WHERE user_id = ?")->execute([$google['id']]);
        $r = $service->issue($google, $session, $scope);
        $blocked = $blocked || (($r['limit'] ?? '') === 'issue');
    }

    $check('issuing is capped per hour', $blocked);

    echo "Password\n";
    $check('a wrong password is refused', !$service->verifyPassword($local, $session, $scope, 'wrong')['ok']);
    $good = $service->verifyPassword($local, $session, $scope, 'Correct-Horse-9!');
    $check('the right password returns a grant', $good['ok']);
    $check('a password grant is still scope-bound', $service->claim($local['id'], $session, 'maintenance.update', $good['token']) === null);
    $check('a google-only account cannot use the password path', !$service->verifyPassword($google, $session, $scope, 'anything')['ok']);

    echo "Audit\n";
    AuditService::record('step_up.verified', 'step_up', $scope, 'success', [
        'scope' => $scope, 'method' => 'password', 'password' => 'SECRET-MARKER', 'code' => '123456', 'token' => 'SECRET-MARKER',
    ], ['id' => $google['id'], 'label' => 'step-up-verify', 'role' => 'admin']);
    $row = (string) $db->query("SELECT metadata FROM admin_audit_logs WHERE actor_label = 'step-up-verify' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $check('metadata is allow-listed (secrets dropped)', str_contains($row, '"scope"') && !str_contains($row, 'SECRET-MARKER') && !str_contains($row, '123456'));
    $check('an unknown action is refused', AuditService::record('nope.nope', 'step_up', null, 'success') === false);
} finally {
    if ($ids) {
        $db->exec('DELETE FROM users WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')');
    }

    $db->exec("DELETE FROM admin_audit_logs WHERE actor_label = 'step-up-verify'");
}

echo str_repeat('-', 40) . PHP_EOL . "Passed: {$passed}  Failed: {$failed}" . PHP_EOL;
exit($failed === 0 ? 0 : 1);