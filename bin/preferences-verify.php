<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Mail\Mail;
use App\Mail\Mailer;
use App\Services\NotificationService;
use App\Services\PreferencesService;

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }

$passed = 0;
$failed = 0;
$check = function (string $name, bool $ok) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL;
};

$db = Database::connection();
$prefs = PreferencesService::make();
$suffix = bin2hex(random_bytes(4));
$scalar = function (string $sql, array $params = []) use ($db): mixed {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};

$db->beginTransaction(); // everything below is rolled back

try {
    $make = function (string $role, string $code) use ($db, $suffix): int {
        $stmt = $db->prepare("INSERT INTO users (fullname, username, email, role, email_verified_at)
            VALUES (:n, :u, :e, :r, NOW())");
        $stmt->execute([':n' => "prefs-verify {$role}", ':u' => "pv{$code}{$suffix}",
            ':e' => "pv-{$code}-{$suffix}@example.test", ':r' => $role]);
        return (int) $db->lastInsertId();
    };
    $member = $make('member', 'mb');
    $moderator = $make('moderator', 'md');
    $admin = $make('admin', 'ad');

    echo "Defaults\n";
    $d = $prefs->forUser($member);
    $check('a new account has the documented defaults', $d['timezone'] === 'Africa/Lagos' && $d['accent'] === 'sakura'
        && $d['accent_saved'] === false && $d['notifications_enabled'] === true && $d['optional_emails_enabled'] === true);

    echo "Time zone\n";
    $check('a valid IANA zone is saved', $prefs->update($member, ['timezone' => 'Europe/London'])['success']
        && $prefs->timezone($member) === 'Europe/London');

    foreach (['Mars/Base', '', 'lagos', 'UTC+1'] as $bad) {
        $r = $prefs->update($member, ['timezone' => $bad]);
        $check("invalid zone '{$bad}' is rejected and nothing changes",
            !$r['success'] && isset($r['errors']['timezone']) && $prefs->timezone($member) === 'Europe/London');
    }

    $check('a non-string zone is rejected', !$prefs->update($member, ['timezone' => ['x']])['success']);
    $check('the zone list comes from PHP and includes Africa/Lagos',
        in_array('Africa/Lagos', array_column(PreferencesService::timezones(), 'id'), true));
    $check('offset labels are formatted correctly', PreferencesService::offsetLabel('Africa/Lagos') === 'UTC+01:00');

    echo "Accent\n";
    $r = $prefs->update($member, ['accent' => 'amber']);
    $check('a valid accent is saved', $r['success'] && $prefs->forUser($member)['accent'] === 'amber'
        && $prefs->forUser($member)['accent_saved'] === true);
    $check('an unknown accent is rejected', !$prefs->update($member, ['accent' => 'hotpink'])['success']
        && !$prefs->update($member, ['accent' => 'emerald'])['success'] && $prefs->forUser($member)['accent'] === 'amber');

    echo "Switches and unknown input\n";
    $check('a non-boolean switch value is rejected', !$prefs->update($member, ['notifications_enabled' => 'false'])['success']
        && $prefs->forUser($member)['notifications_enabled'] === true);
    $r = $prefs->update($member, ['role' => 'admin', 'id' => 1]);
    $check('unknown keys write nothing', !$r['success'] && $scalar('SELECT role FROM users WHERE id = ?', [$member]) === 'member');

    echo "Isolation and role parity\n";
    $check("one user's change never touches another", $prefs->timezone($moderator) === 'Africa/Lagos');

    $payload = ['timezone' => 'Asia/Tokyo', 'accent' => 'teal', 'notifications_enabled' => false, 'optional_emails_enabled' => false];
    $same = true;

    foreach ([$member, $moderator, $admin] as $id) {
        $r = $prefs->update($id, $payload);
        $now = $prefs->forUser($id);
        $same = $same && $r['success'] && $now['timezone'] === 'Asia/Tokyo' && $now['accent'] === 'teal'
            && $now['notifications_enabled'] === false && $now['optional_emails_enabled'] === false;
    }

    $check('member, moderator and admin all use one mechanism', $same);

    echo "Notification enforcement (all three have opted out)\n";
    $title = 'prefs-verify-' . $suffix;
    $count = fn (int $uid, string $t): int => (int) $scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND title = ?', [$uid, $t]);

    $check('an opted-out member gets no optional notification',
        NotificationService::send($member, 'announcement', "{$title}-a") === null);
    $check('an opted-out admin gets no optional notification',
        NotificationService::send($admin, 'blog', "{$title}-b") === null);
    $check('a mandatory type still reaches an opted-out admin',
        NotificationService::send($admin, 'system', "{$title}-c") !== null);

    $prefs->update($moderator, ['notifications_enabled' => true]);
    $check('an opted-in moderator receives the same type', NotificationService::send($moderator, 'blog', "{$title}-d") !== null);

    NotificationService::sendToRole(['admin', 'moderator'], 'blog', "{$title}-e");
    $check('fan-out skips the opted-out admin and reaches the opted-in moderator',
        $count($admin, "{$title}-e") === 0 && $count($moderator, "{$title}-e") === 1);

    NotificationService::sendToRole('admin', 'system', "{$title}-f");
    $check('fan-out of a mandatory type ignores the preference', $count($admin, "{$title}-f") === 1);

    echo "Email gate\n";
    $mailer = new class implements Mailer {
        public int $sent = 0;
        public function send(string $to, string $subject, string $html, ?string $text = null): bool {
            $this->sent++;
            return true;
        }
    };
    $mail = new Mail($mailer, 'http://localhost');

    $check('an optional email is blocked for an opted-out user',
        $mail->sendOptional($member, 'x@example.test', 'S', '<p>x</p>') === false && $mailer->sent === 0);
    $prefs->update($member, ['optional_emails_enabled' => true]);
    $check('an optional email is sent once the user opts in',
        $mail->sendOptional($member, 'x@example.test', 'S', '<p>x</p>') === true && $mailer->sent === 1);

    $prefs->update($member, ['optional_emails_enabled' => false]);
    $before = $mailer->sent;
    $mail->sendVerificationEmail('x@example.test', 'X', 'token');
    $mail->sendPasswordResetEmail('x@example.test', 'X', 'token');
    $mail->sendStepUpCode('x@example.test', 'X', '123456', 'do a thing', 5);
    $check('mandatory account and security emails ignore the preference', $mailer->sent === $before + 3);
} finally {
    $db->rollBack();
}

echo str_repeat('-', 40) . PHP_EOL . "Passed: {$passed}  Failed: {$failed}" . PHP_EOL;
exit($failed === 0 ? 0 : 1);