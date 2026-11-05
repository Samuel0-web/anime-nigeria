<?php
namespace App\Services;

use App\Database\Database;
use App\Support\AchievementRules;
use PDO;

/**
 * The Founding Member window: a fixed, one-time span that starts at the earliest real account and
 * never moves.
 *
 *   anchor_ts  = created_at of the earliest non-deleted account (any role), tie broken by lowest id
 *   cutoff_ts  = anchor_ts + days * 86400                          (days come from the catalogue rule)
 *   eligible   = account.created_at (Unix seconds)  <  cutoff_ts   (start inclusive, end EXCLUSIVE)
 *
 * So an account created at the very last second before the cutoff is a Founding Member and one created
 * exactly at the cutoff is not. Everything is plain seconds, so time zones and DST cannot shift it.
 *
 * initialize() writes the single row ONCE. There is no update or delete path in this class, and the
 * achievement reset never touches the table, so the history cannot be reset by accident.
 */
final class FoundingWindowService {
    public const ROW_ID = 1;
    private const DAY = 86400;

    public function __construct(private PDO $db) {}

    public static function make(): self {
        return new self(Database::connection());
    }

    // ---- pure helpers (no database) -----------------------------------------------------------
    public static function cutoffFor(int $anchorTs, int $days): int {
        if ($anchorTs < 0 || $days < 1) {
            throw new \InvalidArgumentException('The anchor must be a valid time and the window at least one day.');
        }

        return $anchorTs + $days * self::DAY;
    }

    /** Start inclusive (anchor), end exclusive (cutoff). Accounts older than the anchor are also inside. */
    public static function isWithinWindow(int $createdTs, int $cutoffTs): bool {
        return $createdTs < $cutoffTs;
    }

    // ---- reads ----------------------------------------------------------------------------------
    /** @return array{anchor_user_id:?int,window_days:int,anchor_ts:int,cutoff_ts:int,anchor_created_at:string,cutoff_at:string,initialised_at:string}|null */
    public function current(): ?array {
        $stmt = $this->db->prepare('SELECT anchor_user_id, window_days, anchor_ts, cutoff_ts,
                anchor_created_at, cutoff_at, initialised_at
            FROM founding_member_window WHERE id = :id');
        $stmt->execute([':id' => self::ROW_ID]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false) {
            return null;
        }

        return [
            'anchor_user_id' => $row['anchor_user_id'] === null ? null : (int) $row['anchor_user_id'],
            'window_days' => (int) $row['window_days'],
            'anchor_ts' => (int) $row['anchor_ts'],
            'cutoff_ts' => (int) $row['cutoff_ts'],
            'anchor_created_at' => (string) $row['anchor_created_at'],
            'cutoff_at' => (string) $row['cutoff_at'],
            'initialised_at' => (string) $row['initialised_at'],
        ];
    }

    /**
     * What the window WOULD be, from real data. Null when there is no non-deleted account at all
     * (the caller must stop and ask: a date is never invented).
     *
     * @return array{anchor_user_id:int,username:?string,role:string,verified:bool,anchor_ts:int,window_days:int,cutoff_ts:int,anchor_created_at:string,cutoff_at:string}|null
     */
    public function proposal(): ?array {
        $row = $this->db->query('SELECT id, username, role, email_verified_at IS NOT NULL AS verified,
                UNIX_TIMESTAMP(created_at) AS ts
            FROM users WHERE deleted_at IS NULL ORDER BY created_at ASC, id ASC LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);

        if ($row === false || $row['ts'] === null) {
            return null;
        }

        $anchorTs = (int) $row['ts'];
        $days = AchievementRules::foundingWindowDays();
        $cutoffTs = self::cutoffFor($anchorTs, $days);

        return [
            'anchor_user_id' => (int) $row['id'],
            'username' => $row['username'] === null ? null : (string) $row['username'],
            'role' => (string) $row['role'],
            'verified' => (bool) $row['verified'],
            'anchor_ts' => $anchorTs,
            'window_days' => $days,
            'cutoff_ts' => $cutoffTs,
            'anchor_created_at' => gmdate('Y-m-d H:i:s', $anchorTs),
            'cutoff_at' => gmdate('Y-m-d H:i:s', $cutoffTs),
        ];
    }

    /** Active members (not deleted, not banned) created inside the stored window. Empty until initialised. */
    public function eligibleUserIds(): array {
        $window = $this->current();

        if ($window === null) {
            return [];
        }

        $stmt = $this->db->prepare("SELECT id FROM users
            WHERE role = 'member' AND deleted_at IS NULL AND banned_at IS NULL
            AND username IS NOT NULL AND email_verified_at IS NOT NULL
            AND UNIX_TIMESTAMP(created_at) < :cutoff
            ORDER BY id ASC");
        $stmt->bindValue(':cutoff', $window['cutoff_ts'], PDO::PARAM_INT);
        $stmt->execute();

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** For the registration hook: is this one account inside the stored window? False until initialised. */
    public function isEligibleUser(int $userId): bool {
        $window = $this->current();

        if ($window === null) {
            return false;
        }

        $stmt = $this->db->prepare("SELECT UNIX_TIMESTAMP(created_at) FROM users
            WHERE id = :id AND role = 'member' AND deleted_at IS NULL AND banned_at IS NULL
            AND username IS NOT NULL AND email_verified_at IS NOT NULL"
        );

        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $ts = $stmt->fetchColumn();
        return $ts !== false && $ts !== null && self::isWithinWindow((int) $ts, $window['cutoff_ts']);
    }

    // ---- the one write --------------------------------------------------------------------------
    /**
     * Stores the window if (and only if) it is not stored yet. An existing row is returned untouched.
     * $confirmAnchorUserId must equal the account the data currently points at: the operator has seen
     * and approved the anchor, and a changed answer between "look" and "write" aborts instead of guessing.
     * Concurrent callers: the primary key lets exactly one INSERT win; the losers read the winner's row.
     *
     * @return array{created:bool, window:array}
     * @throws \RuntimeException no account to anchor on, or the confirmed anchor does not match
     */
    public function initialize(int $confirmAnchorUserId): array {
        $existing = $this->current();

        if ($existing !== null) {
            return ['created' => false, 'window' => $existing];
        }

        $proposal = $this->proposal();

        if ($proposal === null) {
            throw new \RuntimeException('There is no non-deleted account to anchor the window on. Nothing was stored.');
        }

        if ($proposal['anchor_user_id'] !== $confirmAnchorUserId) {
            throw new \RuntimeException("The earliest account is now #{$proposal['anchor_user_id']}, not "
                . "#{$confirmAnchorUserId}. Re-run the dry run and confirm again. Nothing was stored.");
        }

        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare('INSERT INTO founding_member_window
                    (id, anchor_user_id, window_days, anchor_ts, cutoff_ts, anchor_created_at, cutoff_at, initialised_at)
                VALUES (:id, :user, :days, :anchor, :cutoff, :anchor_at, :cutoff_at, :now)');
            $stmt->bindValue(':id', self::ROW_ID, PDO::PARAM_INT);
            $stmt->bindValue(':user', $proposal['anchor_user_id'], PDO::PARAM_INT);
            $stmt->bindValue(':days', $proposal['window_days'], PDO::PARAM_INT);
            $stmt->bindValue(':anchor', $proposal['anchor_ts'], PDO::PARAM_INT);
            $stmt->bindValue(':cutoff', $proposal['cutoff_ts'], PDO::PARAM_INT);
            $stmt->bindValue(':anchor_at', $proposal['anchor_created_at']);
            $stmt->bindValue(':cutoff_at', $proposal['cutoff_at']);
            $stmt->bindValue(':now', gmdate('Y-m-d H:i:s'));
            $stmt->execute();
            $this->db->commit();
        } catch (\PDOException $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            // Another process stored it first: reuse theirs. Anything else is a real failure.
            $winner = (string) $e->getCode() === '23000' ? $this->current() : null;

            if ($winner === null) {
                throw $e;
            }

            return ['created' => false, 'window' => $winner];
        }

        return ['created' => true, 'window' => $this->current()
            ?? throw new \RuntimeException('The window was stored but could not be read back.')];
    }
}