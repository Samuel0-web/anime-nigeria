<?php
namespace App\Models;
use PDO;

class AnaaOutbox {
    private const CHUNK = 300;

    public function __construct(private PDO $db) {}

    /**
     * Queues the messages of one dispatch: an in_app row for recipients flagged in_app (members only) and an
     * email row for those flagged email (a verified address). The unique (dispatch_id, user_id, channel) key makes
     * a repeat insert throw instead of duplicating, so call it once, inside the transaction that claimed the
     * dispatch. Returns the rows queued.
     *
     * @param list<array{user_id: int, email: bool, in_app: bool}> $recipients
     */
    public function queue(int $dispatchId, array $recipients, string $nextAttemptAt): int {
        $rows = [];

        foreach ($recipients as $recipient) {
            if (!empty($recipient['in_app'])) {
                $rows[] = [(int) $recipient['user_id'], 'in_app'];
            }

            if (!empty($recipient['email'])) {
                $rows[] = [(int) $recipient['user_id'], 'email'];
            }
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), "(?,?,?,'pending',?)"));
            $params = [];

            foreach ($chunk as [$userId, $channel]) {
                array_push($params, $dispatchId, $userId, $channel, $nextAttemptAt);
            }

            $this->db->prepare("INSERT INTO anaa_outbox (dispatch_id, user_id, channel, status, next_attempt_at)
                VALUES {$marks}")->execute($params);
        }

        return count($rows);
    }

    public function countForDispatch(int $dispatchId): int {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM anaa_outbox WHERE dispatch_id = :dispatch_id');
        $stmt->execute([':dispatch_id' => $dispatchId]);
        return (int) $stmt->fetchColumn();
    }

    /** Pending rows of a channel that are due, oldest first. */
    public function due(string $channel, string $now, int $limit): array {
        $stmt = $this->db->prepare("SELECT id, dispatch_id, user_id, channel, attempts FROM anaa_outbox
            WHERE status = 'pending' AND channel = :channel AND next_attempt_at <= :now ORDER BY id ASC LIMIT :limit");
        $stmt->bindValue(':channel', $channel);
        $stmt->bindValue(':now', $now);
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function dueCount(string $channel, string $now): int {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM anaa_outbox
            WHERE status = 'pending' AND channel = :channel AND next_attempt_at <= :now");
        $stmt->execute([':channel' => $channel, ':now' => $now]);

        return (int) $stmt->fetchColumn();
    }

    /** Emails (or in-app messages) delivered after $since. The rolling 24 hours the daily cap counts. */
    public function sentSince(string $channel, string $since): int {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM anaa_outbox
            WHERE status = 'sent' AND channel = :channel AND sent_at > :since");
        $stmt->execute([':channel' => $channel, ':since' => $since]);

        return (int) $stmt->fetchColumn();
    }

    public function markSent(int $id, string $at): void {
        $this->db->prepare("UPDATE anaa_outbox SET status = 'sent', reason = NULL, sent_at = :at
            WHERE id = :id AND status = 'pending'")->execute([':at' => $at, ':id' => $id]);
    }

    public function markSkipped(int $id, string $reason): void {
        $this->db->prepare("UPDATE anaa_outbox SET status = 'skipped', reason = :reason
            WHERE id = :id AND status = 'pending'")->execute([':reason' => $reason, ':id' => $id]);
    }

    /** Stays pending, tried again at $nextAttemptAt. */
    public function reschedule(int $id, int $attempts, string $nextAttemptAt, string $reason): void {
        $this->db->prepare("UPDATE anaa_outbox SET attempts = :attempts, next_attempt_at = :next, reason = :reason
            WHERE id = :id AND status = 'pending'")
            ->execute([':attempts' => $attempts, ':next' => $nextAttemptAt, ':reason' => $reason, ':id' => $id]);
    }

    public function markFailed(int $id, int $attempts, string $reason): void {
        $this->db->prepare("UPDATE anaa_outbox SET status = 'failed', attempts = :attempts, reason = :reason
            WHERE id = :id AND status = 'pending'")->execute([':attempts' => $attempts, ':reason' => $reason, ':id' => $id]);
    }

    /** @return array<int, array<string, array<string, int>>> dispatch id => channel => status => rows */
    public function countsFor(array $dispatchIds): array {
        if ($dispatchIds === []) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($dispatchIds), '?'));
        $stmt = $this->db->prepare("SELECT dispatch_id, channel, status, COUNT(*) AS n FROM anaa_outbox
            WHERE dispatch_id IN ({$marks}) GROUP BY dispatch_id, channel, status");
        $stmt->execute(array_values($dispatchIds));
        $out = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['dispatch_id']][(string) $row['channel']][(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }

    /** Why rows were skipped or failed. @return array<int, list<array{status: string, reason: string, count: int}>> */
    public function issuesFor(array $dispatchIds): array {
        if ($dispatchIds === []) {
            return [];
        }

        $marks = implode(',', array_fill(0, count($dispatchIds), '?'));
        $stmt = $this->db->prepare("SELECT dispatch_id, status, reason, COUNT(*) AS n FROM anaa_outbox
            WHERE dispatch_id IN ({$marks}) AND status IN ('skipped', 'failed') GROUP BY dispatch_id, status, reason ORDER BY n DESC");
        $stmt->execute(array_values($dispatchIds));
        $out = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['dispatch_id']][] = ['status' => (string) $row['status'], 'reason' => (string) ($row['reason'] ?? ''), 'count' => (int) $row['n']];
        }

        return $out;
    }

    /** @return array<string, array<string, int>> channel => status => rows, over the whole edition */
    public function totalsForEdition(int $editionId): array {
        $stmt = $this->db->prepare('SELECT o.channel, o.status, COUNT(*) AS n FROM anaa_outbox o
            INNER JOIN anaa_dispatches d ON d.id = o.dispatch_id WHERE d.edition_id = :edition_id GROUP BY o.channel, o.status');
        $stmt->execute([':edition_id' => $editionId]);
        $out = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['channel']][(string) $row['status']] = (int) $row['n'];
        }

        return $out;
    }
}