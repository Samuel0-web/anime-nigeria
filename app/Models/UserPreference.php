<?php
namespace App\Models;
use PDO;

class UserPreference {
    /** Boolean preference columns. Only these names are ever placed in SQL. */
    public const FLAGS = ['notifications_enabled', 'optional_emails_enabled'];

    public function __construct(private PDO $db) {}

    public function find(int $userId): ?array {
        $stmt = $this->db->prepare('SELECT timezone, accent, notifications_enabled, optional_emails_enabled
            FROM user_preferences WHERE user_id = :user_id LIMIT 1');
        $stmt->execute([':user_id' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /** Creates the row on first save. Only the given columns change. */
    public function save(int $userId, array $values): void {
        $columns = [];
        $params = [':user_id' => $userId];

        foreach ($values as $column => $value) {
            if ($column === 'timezone' || $column === 'accent') {
                $params[":{$column}"] = $value;
            } elseif (in_array($column, self::FLAGS, true)) {
                $params[":{$column}"] = $value ? 1 : 0;
            } else {
                throw new \InvalidArgumentException("Unknown preference '{$column}'.");
            }

            $columns[] = $column;
        }

        if (!$columns) {
            return;
        }

        $names = implode(', ', $columns);
        $marks = implode(', ', array_map(static fn (string $c): string => ":{$c}", $columns));
        $updates = implode(', ', array_map(static fn (string $c): string => "{$c} = VALUES({$c})", $columns));

        $stmt = $this->db->prepare("INSERT INTO user_preferences (user_id, {$names})
            VALUES (:user_id, {$marks}) ON DUPLICATE KEY UPDATE {$updates}");
        $stmt->execute($params);
    }

    /** True when the user has not opted out. A missing row means opted in. */
    public function allows(int $userId, string $flag): bool {
        if (!in_array($flag, self::FLAGS, true)) {
            throw new \InvalidArgumentException("Unknown preference '{$flag}'.");
        }

        $stmt = $this->db->prepare("SELECT {$flag} FROM user_preferences WHERE user_id = :user_id LIMIT 1");
        $stmt->execute([':user_id' => $userId]);
        $value = $stmt->fetchColumn();

        return $value === false ? true : (bool) $value;
    }

    /** @return int[] The subset of $userIds that turned optional in-app notifications off. */
    public function notificationsDisabledAmong(array $userIds): array {
        $disabled = [];

        foreach (array_chunk(array_values($userIds), 500) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->prepare("SELECT user_id FROM user_preferences
                WHERE notifications_enabled = 0 AND user_id IN ({$marks})");
            $stmt->execute($chunk);
            array_push($disabled, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        }

        return $disabled;
    }
}