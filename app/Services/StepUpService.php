<?php
namespace App\Services;

use App\Core\Config;
use App\Database\Database;
use App\Mail\Mail;
use App\Mail\SmtpMailer;
use App\Models\User;
use App\Security\SecretBox;
use PDO;

/**
 * Step-up authentication: proves a signed-in administrator is really present before a sensitive
 * change. Methods are chosen from the account row, never from the request:
 *   - an account with a local password confirms it;
 *   - a Google-only account receives a six-digit email code (HMAC-stored, single-use);
 *   - anything else is "unavailable" and fails closed.
 *
 * A successful verification yields a GRANT: a random token (only its SHA-256 is stored) bound to
 * the user, the login session and ONE scope, valid for GRANT_TTL, usable by one mutation.
 * claim() counts presentations (cap MAX_GRANT_CLAIMS); consume() is the atomic single use and
 * is called inside the mutation's own transaction by ProtectedChangeService.
 *
 * Every state change is a single guarded UPDATE whose row count decides the winner, so
 * concurrent requests cannot reuse a code or a grant. Times use the database clock.
 */
final class StepUpService {
    public const CODE_TTL = 300;
    public const GRANT_TTL = 300;
    public const MAX_ATTEMPTS = 5;
    public const RESEND_COOLDOWN = 60;
    public const MAX_GRANT_CLAIMS = 3;

    private static ?array $scopes = null;
    private User $users;

    public function __construct(private PDO $db, private Mail $mail) {
        $this->users = new User($db);
    }

    public static function make(): self {
        return new self(Database::connection(), new Mail(new SmtpMailer(), (string) Config::get('APP_URL')));
    }

    // =========================================================================
    // Scopes and methods
    // =========================================================================
    /** The scope definition, or null when it is unknown or the user's role may not use it. */
    public function scope(string $scope, array $user): ?array {
        self::$scopes ??= require ROOT_PATH . '/config/step_up_scopes.php';
        $config = self::$scopes[$scope] ?? null;

        return $config !== null && in_array((string) ($user['role'] ?? ''), $config['roles'], true) ? $config : null;
    }

    /** @return array{method:string, masked_email?:string, reason?:string} */
    public function methodFor(array $user): array {
        if (!empty($user['password'])) {
            return ['method' => 'password'];
        }

        $email = (string) ($user['email'] ?? '');

        if (empty($user['email_verified_at']) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['method' => 'unavailable', 'reason' => 'no_verified_email'];
        }

        if (!SecretBox::isConfigured()) {
            return ['method' => 'unavailable', 'reason' => 'not_configured'];
        }

        return ['method' => 'email_code', 'masked_email' => self::maskEmail($email)];
    }

    public function statusFor(array $user, int $sessionId, string $scope): array {
        $config = $this->scope($scope, $user);

        if ($config === null) {
            return ['ok' => false, 'status' => 403];
        }

        $out = ['ok' => true, 'label' => $config['label']] + $this->methodFor($user);

        if ($out['method'] === 'email_code') {
            $out['challenge'] = $this->challengeState($this->activeChallenge((int) $user['id'], $sessionId, $scope));
        }

        return $out;
    }

    // =========================================================================
    // Email code: issue
    // =========================================================================
    public function issue(array $user, int $sessionId, string $scope): array {
        $config = $this->scope($scope, $user);

        if ($config === null) {
            return ['ok' => false, 'status' => 403, 'reason' => 'forbidden'];
        }

        $method = $this->methodFor($user);

        if ($method['method'] !== 'email_code') {
            return ['ok' => false, 'status' => 422, 'reason' => $method['reason'] ?? 'not_needed'];
        }

        $userId = (int) $user['id'];
        $limiter = new RateLimiter($this->db, $userId);

        if ($limiter->tooManyAttempts('step_up_issue')) {
            return ['ok' => false, 'status' => 429, 'limit' => 'issue',
                'retry_after' => $limiter->remainingSeconds('step_up_issue')];
        }

        $active = $this->activeChallenge($userId, $sessionId, $scope);

        if ($active !== null && (int) $active['resend_in'] > 0) {
            return ['ok' => false, 'status' => 429, 'limit' => 'cooldown', 'retry_after' => (int) $active['resend_in']];
        }

        $limiter->hit('step_up_issue');
        $this->cleanup();

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $nonce = bin2hex(random_bytes(16));
        $hash = SecretBox::make()->mac($code, 'step-up-code|' . $nonce);

        $this->db->beginTransaction();

        try {
            // A new code replaces every unused challenge and grant for this scope.
            $this->invalidateActive($userId, $sessionId, $scope);
            $insert = $this->db->prepare("INSERT INTO step_up_challenges
                    (user_id, login_session_id, scope, method, nonce, code_hash, expires_at, last_sent_at)
                VALUES (:user, :session, :scope, 'email_code', :nonce, :hash,
                    NOW() + INTERVAL " . self::CODE_TTL . " SECOND, NOW())");
            $insert->execute([':user' => $userId, ':session' => $sessionId, ':scope' => $scope,
                ':nonce' => $nonce, ':hash' => $hash]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        // The mail goes out after the commit, never inside a database transaction.
        $sent = $this->mail->sendStepUpCode((string) $user['email'], (string) $user['fullname'], $code,
            $config['verb'], intdiv(self::CODE_TTL, 60));
        unset($code);

        if (!$sent) {
            $this->invalidate($id); // an undelivered code must not stay usable

            return ['ok' => false, 'status' => 502, 'reason' => 'delivery'];
        }

        return ['ok' => true, 'masked_email' => $method['masked_email'], 'expires_in' => self::CODE_TTL,
            'resend_in' => self::RESEND_COOLDOWN, 'attempts_left' => self::MAX_ATTEMPTS];
    }

    // =========================================================================
    // Email code: verify
    // =========================================================================
    public function verifyEmailCode(array $user, int $sessionId, string $scope, string $code): array {
        if ($this->scope($scope, $user) === null) {
            return ['ok' => false, 'status' => 403, 'reason' => 'forbidden'];
        }

        if ($this->methodFor($user)['method'] !== 'email_code') {
            return ['ok' => false, 'status' => 422, 'reason' => 'unavailable'];
        }

        $userId = (int) $user['id'];
        $limiter = new RateLimiter($this->db, $userId);

        if ($limiter->tooManyAttempts('step_up_verify')) {
            return ['ok' => false, 'status' => 429, 'limit' => 'verify',
                'retry_after' => $limiter->remainingSeconds('step_up_verify')];
        }

        $row = $this->activeChallenge($userId, $sessionId, $scope);
        $code = trim($code);

        if (!preg_match('/^\d{6}$/D', $code)) {
            // Not a guess, so it does not use up an attempt.
            return $this->invalid($row);
        }

        if ($row === null) {
            $limiter->hit('step_up_verify');

            return $this->invalid(null);
        }

        // Each guess is counted BEFORE it is compared, atomically, so parallel requests
        // cannot exceed MAX_ATTEMPTS.
        $count = $this->db->prepare("UPDATE step_up_challenges SET attempts = attempts + 1
            WHERE id = :id AND verified_at IS NULL AND consumed_at IS NULL AND invalidated_at IS NULL
              AND expires_at > NOW() AND attempts < :max");
        $count->execute([':id' => (int) $row['id'], ':max' => self::MAX_ATTEMPTS]);

        if ($count->rowCount() !== 1) {
            $limiter->hit('step_up_verify');

            return $this->invalid(null);
        }

        $expected = (string) $row['code_hash'];
        $given = SecretBox::make()->mac($code, 'step-up-code|' . $row['nonce']);

        if (hash_equals($expected, $given)) {
            $token = bin2hex(random_bytes(32));
            $promote = $this->db->prepare("UPDATE step_up_challenges
                SET verified_at = NOW(), code_hash = NULL, token_hash = :token,
                    grant_expires_at = NOW() + INTERVAL " . self::GRANT_TTL . " SECOND
                WHERE id = :id AND verified_at IS NULL AND consumed_at IS NULL AND invalidated_at IS NULL
                  AND expires_at > NOW()");
            $promote->execute([':token' => hash('sha256', $token), ':id' => (int) $row['id']]);

            if ($promote->rowCount() === 1) {
                $limiter->clear('step_up_verify');

                return ['ok' => true, 'token' => $token, 'expires_in' => self::GRANT_TTL];
            }

            return $this->invalid(null); // lost a race with a parallel verification
        }

        $limiter->hit('step_up_verify');
        $attempts = (int) $this->scalar('SELECT attempts FROM step_up_challenges WHERE id = :id', [':id' => (int) $row['id']]);

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->invalidate((int) $row['id']);
        }

        return $this->invalid($attempts >= self::MAX_ATTEMPTS ? null : $this->activeChallenge($userId, $sessionId, $scope));
    }

    // =========================================================================
    // Password
    // =========================================================================
    public function verifyPassword(array $user, int $sessionId, string $scope, string $password): array {
        if ($this->scope($scope, $user) === null) {
            return ['ok' => false, 'status' => 403, 'reason' => 'forbidden'];
        }

        $userId = (int) $user['id'];
        $fresh = $this->users->findById($userId);

        if ($fresh === false || $this->methodFor($fresh)['method'] !== 'password') {
            return ['ok' => false, 'status' => 422, 'reason' => 'unavailable'];
        }

        $limiter = new RateLimiter($this->db, $userId);

        if ($limiter->tooManyAttempts('step_up_password')) {
            return ['ok' => false, 'status' => 429, 'limit' => 'password',
                'retry_after' => $limiter->remainingSeconds('step_up_password')];
        }

        // The established mechanism: password_verify() against the stored hash.
        if ($password === '' || !$this->users->verifyPassword($fresh, $password)) {
            $limiter->hit('step_up_password');

            return ['ok' => false, 'status' => 422, 'reason' => 'invalid'];
        }

        $limiter->clear('step_up_password');
        $this->cleanup();
        $token = bin2hex(random_bytes(32));

        $this->db->beginTransaction();

        try {
            $this->invalidateActive($userId, $sessionId, $scope);
            $insert = $this->db->prepare("INSERT INTO step_up_challenges
                    (user_id, login_session_id, scope, method, verified_at, token_hash, grant_expires_at)
                VALUES (:user, :session, :scope, 'password', NOW(), :token,
                    NOW() + INTERVAL " . self::GRANT_TTL . " SECOND)");
            $insert->execute([':user' => $userId, ':session' => $sessionId, ':scope' => $scope,
                ':token' => hash('sha256', $token)]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        return ['ok' => true, 'token' => $token, 'expires_in' => self::GRANT_TTL];
    }

    // =========================================================================
    // Grants (used by the protected mutation)
    // =========================================================================
    /** Counts one presentation of the token. Returns the grant id, or null if it is not valid for this exact use. */
    public function claim(int $userId, int $sessionId, string $scope, ?string $token): ?int {
        if ($token === null || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return null;
        }

        $hash = hash('sha256', $token);
        $claim = $this->db->prepare("UPDATE step_up_challenges SET claims = claims + 1
            WHERE token_hash = :hash AND user_id = :user AND login_session_id = :session AND scope = :scope
              AND verified_at IS NOT NULL AND consumed_at IS NULL AND invalidated_at IS NULL
              AND grant_expires_at > NOW() AND claims < :max");
        $claim->execute([':hash' => $hash, ':user' => $userId, ':session' => $sessionId,
            ':scope' => $scope, ':max' => self::MAX_GRANT_CLAIMS]);

        if ($claim->rowCount() !== 1) {
            return null;
        }

        $id = $this->scalar('SELECT id FROM step_up_challenges WHERE token_hash = :hash', [':hash' => $hash]);

        return $id === false ? null : (int) $id;
    }

    /** The single use. Exactly one caller can ever get true for a grant. Call inside the mutation's transaction. */
    public function consume(int $grantId): bool {
        $stmt = $this->db->prepare("UPDATE step_up_challenges SET consumed_at = NOW()
            WHERE id = :id AND consumed_at IS NULL AND invalidated_at IS NULL AND grant_expires_at > NOW()");
        $stmt->execute([':id' => $grantId]);

        return $stmt->rowCount() === 1;
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function invalid(?array $active): array {
        $state = $this->challengeState($active);

        // One generic answer: wrong, expired, replaced and exhausted codes look the same.
        return ['ok' => false, 'status' => 422, 'reason' => 'invalid', 'challenge' => $state];
    }

    private function challengeState(?array $row): array {
        if ($row === null) {
            return ['active' => false, 'expires_in' => 0, 'resend_in' => 0, 'attempts_left' => 0];
        }

        return ['active' => true, 'expires_in' => (int) $row['expires_in'], 'resend_in' => (int) $row['resend_in'],
            'attempts_left' => max(0, self::MAX_ATTEMPTS - (int) $row['attempts'])];
    }

    private function activeChallenge(int $userId, int $sessionId, string $scope): ?array {
        $stmt = $this->db->prepare("SELECT id, nonce, code_hash, attempts,
                GREATEST(0, TIMESTAMPDIFF(SECOND, NOW(), expires_at)) AS expires_in,
                GREATEST(0, :cooldown - TIMESTAMPDIFF(SECOND, last_sent_at, NOW())) AS resend_in
            FROM step_up_challenges
            WHERE user_id = :user AND login_session_id = :session AND scope = :scope AND method = 'email_code'
              AND verified_at IS NULL AND consumed_at IS NULL AND invalidated_at IS NULL
              AND expires_at > NOW() AND attempts < :max
            ORDER BY id DESC LIMIT 1");
        $stmt->execute([':cooldown' => self::RESEND_COOLDOWN, ':user' => $userId, ':session' => $sessionId,
            ':scope' => $scope, ':max' => self::MAX_ATTEMPTS]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function invalidateActive(int $userId, int $sessionId, string $scope): void {
        $stmt = $this->db->prepare("UPDATE step_up_challenges SET invalidated_at = NOW()
            WHERE user_id = :user AND login_session_id = :session AND scope = :scope
              AND consumed_at IS NULL AND invalidated_at IS NULL");
        $stmt->execute([':user' => $userId, ':session' => $sessionId, ':scope' => $scope]);
    }

    private function invalidate(int $id): void {
        $stmt = $this->db->prepare('UPDATE step_up_challenges SET invalidated_at = NOW()
            WHERE id = :id AND invalidated_at IS NULL');
        $stmt->execute([':id' => $id]);
    }

    private function cleanup(): void {
        $this->db->exec('DELETE FROM step_up_challenges WHERE created_at < NOW() - INTERVAL 1 DAY LIMIT 200');
    }

    private function scalar(string $sql, array $params): mixed {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }

    private static function maskEmail(string $email): string {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1) . '***@' . $domain;
    }
}