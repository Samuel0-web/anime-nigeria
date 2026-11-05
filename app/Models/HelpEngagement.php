<?php
namespace App\Models;
use PDO;

class HelpEngagement {
    /** Fewer than this many seconds since the previous beat earns nothing; more than CAP earns CAP. */
    private const MIN_GAP = 5;
    private const CAP = 12;

    public function __construct(private PDO $db) {}

    // ---- feedback --------------------------------------------------------------------------------------------
    public function setFeedback(int $articleId, int $userId, bool $helpful, ?string $comment): void {
        $this->db->prepare("INSERT INTO help_article_feedback (article_id, user_id, helpful, comment)
            VALUES (:a, :u, :h1, :c1) ON DUPLICATE KEY UPDATE helpful = :h2, comment = :c2")
            ->execute([':a' => $articleId, ':u' => $userId, ':h1' => (int) $helpful, ':c1' => $comment,
                ':h2' => (int) $helpful, ':c2' => $comment]);
    }

    public function feedbackFor(int $articleId, int $userId): array|false {
        $stmt = $this->db->prepare("SELECT helpful, comment FROM help_article_feedback
            WHERE article_id = :a AND user_id = :u LIMIT 1");
        $stmt->execute([':a' => $articleId, ':u' => $userId]);

        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    /** @return array{helpful:int,not_helpful:int} */
    public function summary(int $articleId): array {
        $stmt = $this->db->prepare("SELECT COALESCE(SUM(helpful = 1), 0) AS yes, COALESCE(SUM(helpful = 0), 0) AS no
            FROM help_article_feedback WHERE article_id = :a");
        $stmt->execute([':a' => $articleId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return ['helpful' => (int) $row['yes'], 'not_helpful' => (int) $row['no']];
    }

    /** Anonymous: no user is selected. */
    public function comments(int $articleId, int $limit): array {
        $stmt = $this->db->prepare("SELECT comment, updated_at FROM help_article_feedback
            WHERE article_id = :a AND helpful = 0 AND comment IS NOT NULL ORDER BY updated_at DESC, id DESC
            LIMIT " . (int) $limit);
        $stmt->execute([':a' => $articleId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ---- reading time ----------------------------------------------------------------------------------------
    /**
     * One heartbeat. Credit is measured by the SERVER from the previous beat, so a client cannot choose how
     * much time it earns: beats closer than MIN_GAP earn nothing, a long silence earns at most CAP, and the
     * first beat of a day earns nothing. The qualified flag is set here and never reported to the browser.
     */
    public function beat(int $articleId, int $userId, string $now, int $threshold): void {
        $gap = 'TIMESTAMPDIFF(SECOND, last_beat_at, :now%d)';

        $this->db->prepare("INSERT INTO help_article_reads (article_id, user_id, read_date, seconds, qualified, last_beat_at)
            VALUES (:a, :u, :d, 0, 0, :n0)
            ON DUPLICATE KEY UPDATE
                seconds = LEAST(65000, seconds + IF(" . sprintf($gap, 1) . " >= " . self::MIN_GAP . ",
                    LEAST(" . self::CAP . ", " . sprintf($gap, 2) . "), 0)),
                last_beat_at = IF(" . sprintf($gap, 3) . " >= " . self::MIN_GAP . ", :now4, last_beat_at)")
            ->execute([':a' => $articleId, ':u' => $userId, ':d' => substr($now, 0, 10), ':n0' => $now,
                ':now1' => $now, ':now2' => $now, ':now3' => $now, ':now4' => $now]);

        $this->db->prepare("UPDATE help_article_reads SET qualified = 1
            WHERE article_id = :a AND user_id = :u AND read_date = :d AND qualified = 0
            AND seconds >= " . (int) $threshold)
            ->execute([':a' => $articleId, ':u' => $userId, ':d' => substr($now, 0, 10)]);
    }

    public function trim(string $beforeDate): int {
        $stmt = $this->db->prepare("DELETE FROM help_article_reads WHERE read_date < :d");
        $stmt->execute([':d' => $beforeDate]);

        return $stmt->rowCount();
    }
}