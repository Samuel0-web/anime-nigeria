<?php
namespace App\Models;
use PDO;

class Notification {
    // UNIX_TIMESTAMP() keeps relative time correct whatever the DB session timezone is.
    private const COLUMNS = 'id, user_id, type, title, description, icon, accent, url,
        cta_label, meta, read_at, UNIX_TIMESTAMP(created_at) AS created_ts'
    ;

    public function __construct(private PDO $db) {}

    public function create(int $userId, array $row): int {
        $stmt = $this->db->prepare("INSERT INTO notifications
                (user_id, type, title, description, icon, accent, url, cta_label, meta)
            VALUES (:user_id, :type, :title, :description, :icon, :accent, :url, :cta_label, :meta)
        ");
        $stmt->execute([
            ':user_id'     => $userId,
            ':type'        => $row['type'],
            ':title'       => $row['title'],
            ':description' => $row['description'],
            ':icon'        => $row['icon'],
            ':accent'      => $row['accent'],
            ':url'         => $row['url'],
            ':cta_label'   => $row['cta_label'],
            ':meta'        => $row['meta'] ?? null,
        ]);

        return (int) $this->db->lastInsertId();
    }

    /** One independent row per recipient, in chunked multi-row INSERTs. */
    public function createMany(array $userIds, array $row): void {
        foreach (array_chunk($userIds, 500) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '(?,?,?,?,?,?,?,?,?)'));
            $params = [];

            foreach ($chunk as $userId) {
                array_push($params, $userId, $row['type'], $row['title'], $row['description'],
                    $row['icon'], $row['accent'], $row['url'], $row['cta_label'], $row['meta'] ?? null);
            }

            $stmt = $this->db->prepare("INSERT INTO notifications
                    (user_id, type, title, description, icon, accent, url, cta_label, meta)
                VALUES {$placeholders}
            ");
            $stmt->execute($params);
        }
    }

    /**
     * Newest first. $types limits to those types, $beforeId is the pagination
     * cursor (id < ...), $ceilingId caps the snapshot (id <= ...).
     */
    public function page(int $userId, ?array $types, ?int $beforeId, ?int $ceilingId, int $limit): array {
        $where = ['user_id = :user_id'];
        $params = [':user_id' => $userId];

        if ($types !== null) {
            if ($types === []) {
                return [];
            }

            $names = [];

            foreach (array_values($types) as $i => $type) {
                $names[] = ":type{$i}";
                $params[":type{$i}"] = $type;
            }

            $where[] = 'type IN (' . implode(', ', $names) . ')';
        }

        if ($beforeId !== null) {
            $where[] = 'id < :before_id';
            $params[':before_id'] = $beforeId;
        }

        if ($ceilingId !== null) {
            $where[] = 'id <= :ceiling_id';
            $params[':ceiling_id'] = $ceilingId;
        }

        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM notifications
            WHERE ' . implode(' AND ', $where) . ' ORDER BY id DESC LIMIT :limit');

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Rows created after $afterId, oldest first (used by the SSE stream). */
    public function after(int $userId, int $afterId, int $limit): array {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM notifications
            WHERE user_id = :user_id AND id > :after_id ORDER BY id ASC LIMIT :limit');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':after_id', $afterId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Unread achievement notifications that carry a slug, created within the last $withinSeconds, with
     * id > $afterId, oldest first. Feeds the unlock banner only; raw columns, no presentation.
     */
    public function bannerCandidates(int $userId, int $afterId, int $withinSeconds, int $limit): array {
        $seconds = max(1, min(600, $withinSeconds)); // an int, so safe to inline

        $stmt = $this->db->prepare("SELECT id, meta, UNIX_TIMESTAMP(created_at) AS created_ts FROM notifications
            WHERE user_id = :user_id AND type = 'achievement' AND meta IS NOT NULL AND read_at IS NULL
              AND id > :after_id AND created_at >= (NOW() - INTERVAL {$seconds} SECOND)
            ORDER BY id ASC LIMIT :limit");
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':after_id', $afterId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function unreadCount(int $userId): int {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM notifications
            WHERE user_id = :user_id AND read_at IS NULL');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    public function maxId(int $userId): int {
        $stmt = $this->db->prepare('SELECT COALESCE(MAX(id), 0) FROM notifications
            WHERE user_id = :user_id');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** Marks only rows with id <= $boundaryId. Anything newer is untouched. */
    public function markReadUpTo(int $userId, int $boundaryId): int {
        $stmt = $this->db->prepare('UPDATE notifications SET read_at = CURRENT_TIMESTAMP
            WHERE user_id = :user_id AND read_at IS NULL AND id <= :boundary');
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':boundary', $boundaryId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->rowCount();
    }

    /** Deletes only rows that belong to $userId; foreign ids are silently ignored. */
    public function deleteOwned(int $userId, array $ids): int {
        if (!$ids) {
            return 0;
        }

        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare("DELETE FROM notifications WHERE user_id = ? AND id IN ({$marks})");
        $stmt->execute([$userId, ...array_values($ids)]);

        return $stmt->rowCount();
    }

    public function roleOf(int $userId): ?string {
        $stmt = $this->db->prepare('SELECT role FROM users
            WHERE id = :id AND banned_at IS NULL AND deleted_at IS NULL');
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $role = $stmt->fetchColumn();

        return $role === false ? null : (string) $role;
    }

    /** @return int[] Eligible user ids; one SELECT, so a user can appear only once. */
    public function recipientIds(array $roles, array $excludeIds = []): array {
        if (!$roles) {
            return [];
        }

        $sql = 'SELECT id FROM users WHERE role IN (' . implode(',', array_fill(0, count($roles), '?')) . ')
            AND banned_at IS NULL AND deleted_at IS NULL';
        $params = array_values($roles);

        if ($excludeIds) {
            $sql .= ' AND id NOT IN (' . implode(',', array_fill(0, count($excludeIds), '?')) . ')';
            array_push($params, ...array_values($excludeIds));
        }

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }
}