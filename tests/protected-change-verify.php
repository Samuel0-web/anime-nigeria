<?php
declare(strict_types=1);

require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Mail\Mail;
use App\Mail\Mailer;
use App\Models\User;
use App\Services\ProtectedChangeService;
use App\Services\RateLimiter;
use App\Services\StepUpService;

if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }

$passed = 0;
$failed = 0;
$check = function (string $name, bool $ok) use (&$passed, &$failed): void {
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . PHP_EOL;
};

$db = Database::connection();
$suffix = bin2hex(random_bytes(4));
$password = 'Correct-Horse-9!';
$scalar = function (string $sql, array $params = []) use ($db): mixed {
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn();
};

$stmt = $db->prepare("INSERT INTO users (fullname, username, email, password, auth_provider, role, email_verified_at)
    VALUES ('pc-start', :u, :e, :p, 'local', 'admin', NOW())");
$stmt->execute([':u' => "pc{$suffix}", ':e' => "pc-{$suffix}@example.test", ':p' => password_hash($password, PASSWORD_DEFAULT)]);
$id = (int) $db->lastInsertId();

try {
    $user = (new User($db))->findById($id);
    $mailer = new class implements Mailer {
        public bool $ok = true;
        public string $last = '';
        public function send(string $to, string $subject, string $html, ?string $text = null): bool {
            $this->last = $html;
            return $this->ok;
        }
    };
    $mail = new Mail($mailer, 'http://localhost');
    $step = new StepUpService($db, $mail);
    $protected = new ProtectedChangeService($step, $db, $mail);

    $session = 910001;
    $scope = 'maintenance.update';
    $action = 'system_config.maintenance.updated';
    $calls = 0;

    $mint = fn (): string => $step->verifyPassword($user, $session, $scope, $password)['token'];
    $okPrepare = static fn (): array => ['errors' => [], 'context' => null];
    $badPrepare = static fn (): array => ['errors' => ['general' => 'nope'], 'reason' => 'validation'];
    $goodCommit = function () use ($db, $id, &$calls): array {
        $calls++;
        $db->prepare('UPDATE users SET fullname = ? WHERE id = ?')->execute(["pc-done-{$calls}", $id]);
        return ['summary' => ['Test change'], 'metadata' => ['enabled' => true, 'previous_enabled' => false, 'message_changed' => false]];
    };
    $run = fn (?string $token, callable $prepare, callable $commit) => $protected->execute(
        $user, $session, $scope, $token, $action, 'system_config', 'maintenance', $prepare, $commit);
    $fullname = fn (): string => (string) $scalar('SELECT fullname FROM users WHERE id = ?', [$id]);
    $audited = fn (string $act, string $outcome): int => (int) $scalar(
        'SELECT COUNT(*) FROM admin_audit_logs WHERE actor_user_id = ? AND action = ? AND outcome = ?', [$id, $act, $outcome]);

    echo "No valid grant\n";
    $r = $run(null, $okPrepare, $goodCommit);
    $check('a change without a grant is refused', !$r['success'] && $r['status'] === 403
        && ($r['code'] ?? '') === 'step_up_required' && $calls === 0);
    $check('the refusal is audited as denied', $audited('step_up.grant_rejected', 'denied') >= 1);
    $r = $run(str_repeat('a', 64), $okPrepare, $goodCommit);
    $check('a made-up token is refused', !$r['success'] && $r['status'] === 403 && $calls === 0);

    $mod = $user;
    $mod['role'] = 'moderator';
    $r = $protected->execute($mod, $session, $scope, $mint(), $action, 'system_config', 'maintenance', $okPrepare, $goodCommit);
    $check('a moderator cannot use an admin scope even with a valid token',
        !$r['success'] && $r['status'] === 403 && ($r['code'] ?? '') === 'forbidden' && $calls === 0);

    echo "Failure changes nothing\n";
    $token = $mint();
    $r = $run($token, $badPrepare, $goodCommit);
    $check('failed validation returns 422 and applies nothing', !$r['success'] && $r['status'] === 422 && $calls === 0);
    $check('the failure is audited', $audited($action, 'failure') === 1);

    echo "Success\n";
    $r = $run($token, $okPrepare, $goodCommit);
    $check('the same grant then succeeds', $r['success'] && $calls === 1 && $fullname() === 'pc-done-1');
    $check('success is audited exactly once', $audited($action, 'success') === 1);
    $check('a security notice was emailed', ($r['notification'] ?? '') === 'sent' && str_contains($mailer->last, 'Test change'));
    $check('the notice carries no password or token',
        !str_contains($mailer->last, $password) && !str_contains($mailer->last, $token));

    echo "Replay and presentation cap\n";
    $r = $run($token, $okPrepare, $goodCommit);
    $check('a used grant cannot be replayed', !$r['success'] && $r['status'] === 403 && $calls === 1);

    $token = $mint();

    for ($i = 0; $i < 3; $i++) {
        $run($token, $badPrepare, $goodCommit);
    }

    $r = $run($token, $okPrepare, $goodCommit);
    $check('a grant stops working after 3 presentations even if each failed',
        !$r['success'] && $r['status'] === 403 && $calls === 1);

    echo "Atomicity (this section logs one expected error line)\n";
    $token = $mint();
    $before = $fullname();
    $successBefore = $audited($action, 'success');
    $r = $run($token, $okPrepare, function () use ($db, $id): array {
        $db->prepare('UPDATE users SET fullname = ? WHERE id = ?')->execute(['should-roll-back', $id]);
        throw new \RuntimeException('boom');
    });
    $check('a failing commit rolls everything back', !$r['success'] && $r['status'] === 500
        && $fullname() === $before && $audited($action, 'success') === $successBefore);

    $token = $mint();
    $before = $fullname();
    $r = $protected->execute($user, $session, $scope, $token, 'system_config.nope', 'system_config', 'maintenance',
        $okPrepare, $goodCommit);
    $check('a change cannot commit without its audit record', !$r['success'] && $r['status'] === 500 && $fullname() === $before);

    echo "Notification failure\n";
    $mailer->ok = false;
    $r = $run($mint(), $okPrepare, $goodCommit);
    $check('a failed notice does not undo the change',
        $r['success'] && ($r['notification'] ?? '') === 'failed' && str_starts_with($fullname(), 'pc-done-'));
    $check('the failed notice is audited', $audited('system_config.change_notified', 'failure') >= 1);
    $mailer->ok = true;
} finally {
    $db->prepare('DELETE FROM admin_audit_logs WHERE actor_user_id = ?')->execute([$id]);
    (new RateLimiter($db, $id))->clear('audit_event');
    $db->prepare('DELETE FROM users WHERE id = ?')->execute([$id]);
}

echo str_repeat('-', 40) . PHP_EOL . "Passed: {$passed}  Failed: {$failed}" . PHP_EOL;
exit($failed === 0 ? 0 : 1);