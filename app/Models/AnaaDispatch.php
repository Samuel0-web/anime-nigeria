<?php
namespace App\Models;
use PDO;

class AnaaDispatch {
    public function __construct(private PDO $db) {}

    /** @return array<string, true> every dispatch key already in the ledger for the edition */
    public function keys(int $editionId): array {
        $stmt = $this->db->prepare('SELECT dispatch_key FROM anaa_dispatches WHERE edition_id = :edition_id');
        $stmt->execute([':edition_id' => $editionId]);

        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }

    /** The status of one ledger row, or null when the key has never been claimed. */
    public function statusOf(int $editionId, string $key): ?string {
        $stmt = $this->db->prepare('SELECT status FROM anaa_dispatches
            WHERE edition_id = :edition_id AND dispatch_key = :dispatch_key LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':dispatch_key' => $key]);
        $value = $stmt->fetchColumn();
        return $value === false ? null : (string) $value;
    }

    /**
     * The status and reason of one ledger row, or null when the key has never been claimed.
     *
     * @return array{status: string, reason: ?string}|null
     */
    public function rowOf(int $editionId, string $key): ?array {
        $stmt = $this->db->prepare('SELECT status, reason FROM anaa_dispatches
            WHERE edition_id = :edition_id AND dispatch_key = :dispatch_key LIMIT 1');
        $stmt->execute([':edition_id' => $editionId, ':dispatch_key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : ['status' => (string) $row['status'], 'reason' => $row['reason'] === null ? null : (string) $row['reason']];
    }

    /**
     * Turns a ledger row that was skipped only for $reason back into a queued one, in place: the same row, so the
     * unique key still guarantees a single campaign. The conditional UPDATE is the guard, only one caller can win
     * it. Returns the dispatch id when this call revived the row, or null when the row is missing, was never
     * skipped, or was skipped for any other reason (all left exactly as they are).
     */
    public function reviveSkipped(int $editionId, string $key, string $reason): ?int {
        $stmt = $this->db->prepare("UPDATE anaa_dispatches SET status = 'queued', reason = NULL, completed_at = NULL
            WHERE edition_id = :edition_id AND dispatch_key = :dispatch_key AND status = 'skipped' AND reason = :reason");
        $stmt->execute([':edition_id' => $editionId, ':dispatch_key' => $key, ':reason' => $reason]);

        if ($stmt->rowCount() !== 1) {
            return null;
        }

        $id = $this->db->prepare('SELECT id FROM anaa_dispatches WHERE edition_id = :edition_id AND dispatch_key = :dispatch_key LIMIT 1');
        $id->execute([':edition_id' => $editionId, ':dispatch_key' => $key]);
        return (int) $id->fetchColumn();
    }

    public function find(int $id): ?array {
        $stmt = $this->db->prepare('SELECT id, edition_id, kind, dispatch_key, audience, status, reason, payload,
                due_at, recipients, completed_at FROM anaa_dispatches WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    /**
     * Claims a dispatch under UNIQUE (edition_id, dispatch_key). Returns the new id, or null when the key is
     * already in the ledger (someone else claimed it, or an earlier run did). Any other failure is thrown.
     *
     * @param array<string, mixed> $payload
     */
    public function claim(int $editionId, string $kind, string $key, string $audience, string $status,
        ?string $reason, array $payload, string $dueAt
    ): ?int {
        try {
            $this->db->prepare('INSERT INTO anaa_dispatches
                    (edition_id, kind, dispatch_key, audience, status, reason, payload, due_at)
                VALUES (:edition_id, :kind, :dispatch_key, :audience, :status, :reason, :payload, :due_at)')
                ->execute([
                    ':edition_id' => $editionId,
                    ':kind' => $kind,
                    ':dispatch_key' => $key,
                    ':audience' => $audience,
                    ':status' => $status,
                    ':reason' => $reason,
                    ':payload' => $payload === [] ? null : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    ':due_at' => $dueAt,
                ]);
        } catch (\PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062) {
                return null;
            }

            throw $e;
        }

        return (int) $this->db->lastInsertId();
    }

    /** Sets the outcome of a claimed dispatch. $completedAt is a UTC 'Y-m-d H:i:s', or null while it is still queued. */
    public function finish(int $id, string $status, int $recipients, ?string $reason, ?string $completedAt): void {
        $this->db->prepare('UPDATE anaa_dispatches SET status = :status, recipients = :recipients, reason = :reason,
                completed_at = :completed_at WHERE id = :id')
            ->execute([
                ':status' => $status,
                ':recipients' => $recipients,
                ':reason' => $reason,
                ':completed_at' => $completedAt,
                ':id' => $id,
            ]);
    }

    /** Marks queued dispatches whose outbox rows are all settled (sent, skipped or failed) as completed. */
    public function completeSettled(string $at): int {
        $stmt = $this->db->prepare("UPDATE anaa_dispatches d SET d.status = 'completed', d.completed_at = :at
            WHERE d.status = 'queued'
              AND NOT EXISTS (SELECT 1 FROM anaa_outbox o WHERE o.dispatch_id = d.id AND o.status = 'pending')");
              
        $stmt->execute([':at' => $at]);
        return $stmt->rowCount();
    }

    /** Newest first. created_ts is a Unix timestamp, so it never depends on the database time zone. */
    public function recent(int $editionId, int $limit): array {
        $stmt = $this->db->prepare('SELECT id, kind, dispatch_key, audience, status, reason, payload, due_at, recipients,
                completed_at, UNIX_TIMESTAMP(created_at) AS created_ts
            FROM anaa_dispatches WHERE edition_id = :edition_id ORDER BY id DESC LIMIT :limit');

        $stmt->bindValue(':edition_id', $editionId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}