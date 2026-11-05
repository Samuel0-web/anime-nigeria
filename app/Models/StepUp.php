<?php
namespace App\Models;
use PDO;

/**
 * Persistence for step-up challenges (one-time codes) and grants. Every state change is a single
 * conditional UPDATE, so concurrent requests cannot both succeed. All times are UTC and come from
 * the database clock (UTC_TIMESTAMP()), so PHP and DB clocks can never disagree.
 */
class StepUp {
    public function __construct(private PDO $db) {}

    public function purgeOld(): void {
        $this->db->exec('DELETE FROM step_up_challenges WHERE created_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)');
        $this->db->exec('DELETE FROM step_up_grants WHERE created_at < (UTC_TIMESTAMP() - INTERVAL 1 DAY)');
    }

    // ---------------------------------------------------------------- challenges
    public function cooldownRemaining(int $userId, string $scope, int $cooldown): int {
        $stmt = $this->db->prepare('SELECT TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP())
            FROM step_up_challenges WHERE user_id = :u AND scope = :scope ORDER BY id DESC LIMIT 1');
        $stmt->execute([':u' => $userId, ':scope' => $scope]);
        $age = $stmt->fetchColumn();

        return $age === false ? 0 : max(0, $cooldown - (int) $age);
    }

    /** @return array{count:int, oldest_age:int} Issuances for this account within the window. */
    public function issueStats(int $userId, int $window): array {
        $stmt = $this->db->prepare('SELECT COUNT(*) AS c,
                COALESCE(MAX(TIMESTAMPDIFF(SECOND, created_at, UTC_TIMESTAMP())), 0) AS oldest
            FROM step_up_challenges
            WHERE user_id = :u AND created_at > (UTC_TIMESTAMP() - INTERVAL :w SECOND)');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':w', $window, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return ['count' => (int) $row['c'], 'oldest_age' => (int) $row['oldest']];
    }

    public function invalidateActive(int $userId, string $scope): void {
        $stmt = $this->db->prepare('UPDATE step_up_challenges SET invalidated_at = UTC_TIMESTAMP()
            WHERE user_id = :u AND scope = :scope AND consumed_at IS NULL AND invalidated_at IS NULL');
        $stmt->execute([':u' => $userId, ':scope' => $scope]);
    }

    public function createChallenge(int $userId, int $sessionId, string $scope, string $hash, int $ttl): int {
        $stmt = $this->db->prepare('INSERT INTO step_up_challenges
                (user_id, login_session_id, scope, code_hash, expires_at)
            VALUES (:u, :s, :scope, :hash, UTC_TIMESTAMP() + INTERVAL :ttl SECOND)');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':s', $sessionId, PDO::PARAM_INT);
        $stmt->bindValue(':scope', $scope);
        $stmt->bindValue(':hash', $hash);
        $stmt->bindValue(':ttl', $ttl, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $this->db->lastInsertId();
    }

    public function findActive(int $userId, int $sessionId, string $scope, int $maxAttempts): ?array {
        $stmt = $this->db->prepare('SELECT id, code_hash, attempts,
                GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), expires_at)) AS ttl_left
            FROM step_up_challenges
            WHERE user_id = :u AND login_session_id = :s AND scope = :scope
              AND consumed_at IS NULL AND invalidated_at IS NULL
              AND expires_at > UTC_TIMESTAMP() AND attempts < :max
            ORDER BY id DESC LIMIT 1');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':s', $sessionId, PDO::PARAM_INT);
        $stmt->bindValue(':scope', $scope);
        $stmt->bindValue(':max', $maxAttempts, PDO::PARAM_INT);
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Reserves one guess BEFORE comparing, so concurrent guesses can never exceed the limit. */
    public function takeAttempt(int $id, int $maxAttempts): bool {
        $stmt = $this->db->prepare('UPDATE step_up_challenges SET attempts = attempts + 1
            WHERE id = :id AND consumed_at IS NULL AND invalidated_at IS NULL
              AND expires_at > UTC_TIMESTAMP() AND attempts < :max');
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':max', $maxAttempts, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->rowCount() === 1;
    }

    public function attemptsUsed(int $id): int {
        $stmt = $this->db->prepare('SELECT attempts FROM step_up_challenges WHERE id = :id');
        $stmt->execute([':id' => $id]);

        return (int) $stmt->fetchColumn();
    }

    public function invalidate(int $id): void {
        $stmt = $this->db->prepare('UPDATE step_up_challenges SET invalidated_at = UTC_TIMESTAMP()
            WHERE id = :id AND invalidated_at IS NULL');
        $stmt->execute([':id' => $id]);
    }

    /** Single use: exactly one caller can flip consumed_at from NULL. */
    public function consume(int $id): bool {
        $stmt = $this->db->prepare('UPDATE step_up_challenges SET consumed_at = UTC_TIMESTAMP()
            WHERE id = :id AND consumed_at IS NULL AND invalidated_at IS NULL AND expires_at > UTC_TIMESTAMP()');
        $stmt->execute([':id' => $id]);

        return $stmt->rowCount() === 1;
    }

    // ---------------------------------------------------------------- grants
    public function createGrant(int $userId, int $sessionId, string $scope, string $method,
        string $tokenHash, int $ttl
    ): void {
        $stmt = $this->db->prepare('INSERT INTO step_up_grants
                (user_id, login_session_id, scope, method, token_hash, expires_at)
            VALUES (:u, :s, :scope, :method, :hash, UTC_TIMESTAMP() + INTERVAL :ttl SECOND)');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':s', $sessionId, PDO::PARAM_INT);
        $stmt->bindValue(':scope', $scope);
        $stmt->bindValue(':method', $method);
        $stmt->bindValue(':hash', $tokenHash);
        $stmt->bindValue(':ttl', $ttl, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function revokeGrants(int $userId, int $sessionId, string $scope): void {
        $stmt = $this->db->prepare('UPDATE step_up_grants SET consumed_at = UTC_TIMESTAMP()
            WHERE user_id = :u AND login_session_id = :s AND scope = :scope AND consumed_at IS NULL');
        $stmt->execute([':u' => $userId, ':s' => $sessionId, ':scope' => $scope]);
    }

    public function grantUsable(int $userId, int $sessionId, string $scope, string $tokenHash): bool {
        $stmt = $this->db->prepare('SELECT 1 FROM step_up_grants
            WHERE token_hash = :hash AND user_id = :u AND login_session_id = :s AND scope = :scope
              AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP() LIMIT 1');
        $stmt->execute([':hash' => $tokenHash, ':u' => $userId, ':s' => $sessionId, ':scope' => $scope]);

        return $stmt->fetchColumn() !== false;
    }

    /** Atomic and single-use. Call it inside the transaction that applies the change. */
    public function consumeGrant(int $userId, int $sessionId, string $scope, string $tokenHash): bool {
        $stmt = $this->db->prepare('UPDATE step_up_grants SET consumed_at = UTC_TIMESTAMP()
            WHERE token_hash = :hash AND user_id = :u AND login_session_id = :s AND scope = :scope
              AND consumed_at IS NULL AND expires_at > UTC_TIMESTAMP()');
        $stmt->execute([':hash' => $tokenHash, ':u' => $userId, ':s' => $sessionId, ':scope' => $scope]);

        return $stmt->rowCount() === 1;
    }
}