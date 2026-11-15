<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Services\Awards\AccountRetention;
use PDO;

final class DeletedAccountPurgeService {
    public const RETENTION_DAYS = 30;
    private const MAX_PER_RUN = 100;
    private const AVATAR_PATTERN = '/^[a-f0-9]{32}\.(?:png|jpg)$/';

    private string $avatarDirectory;

    public function __construct(private PDO $db, ?string $avatarDirectory = null) {
        $this->avatarDirectory = rtrim(
            $avatarDirectory ?? (STORAGE_PATH . '/uploads/avatars'),
            '/\\'
        );
    }

    public static function make(): self {
        return new self(Database::connection());
    }

    /**
     * Permanently remove accounts deleted at least 30 days ago.
     *
     * Accounts that voted (original or runoff) in a running edition are skipped and counted in
     * skipped_protected. They stay soft-deleted and are picked up by a later run once the edition
     * reaches winners or archived.
     *
     * @param int|null $now UNIX time, primarily for tests
     * @param int[]|null $onlyUserIds restrict to these users, primarily for tests
     * @return array{users:int, avatars:int, failed:int, skipped_protected:int}
     */
    public function purgeExpired(?int $now = null, ?array $onlyUserIds = null): array {
        $cutoff = gmdate('Y-m-d H:i:s', ($now ?? time()) - self::RETENTION_DAYS * 86400);
        $result = ['users' => 0, 'avatars' => 0, 'failed' => 0, 'skipped_protected' => 0];
        $afterId = 0;
        $handled = 0;

        while ($handled < self::MAX_PER_RUN) {
            $ids = $this->expiredUserIds($cutoff, $onlyUserIds, $afterId);

            if ($ids === []) {
                break;
            }

            $afterId = $ids[array_key_last($ids)];
            $protected = array_flip(AccountRetention::protectedAmong($ids, $this->db));

            foreach ($ids as $userId) {
                if (isset($protected[$userId])) {
                    $result['skipped_protected']++;
                    continue;
                }

                if ($handled >= self::MAX_PER_RUN) {
                    break 2;
                }

                $handled++;

                try {
                    $outcome = $this->purgeOne($userId, $cutoff);

                    if ($outcome['status'] === 'purged') {
                        $result['users']++;
                        $result['avatars'] += $outcome['avatar'] ? 1 : 0;
                    } elseif ($outcome['status'] === 'protected') {
                        $result['skipped_protected']++;
                    }
                } catch (\Throwable $e) {
                    if ($this->db->inTransaction()) {
                        $this->db->rollBack();
                    }

                    Logger::error($e);
                    $result['failed']++;
                }
            }
        }

        return $result;
    }

    /** @return int[] the next page of expired account ids after $afterId, in id order */
    private function expiredUserIds(string $cutoff, ?array $onlyUserIds, int $afterId): array {
        $sql = 'SELECT id FROM users WHERE deleted_at IS NOT NULL AND deleted_at <= :cutoff AND id > :after';
        $params = [':cutoff' => $cutoff, ':after' => $afterId];

        if ($onlyUserIds !== null) {
            $ids = array_values(array_unique(array_filter(
                array_map('intval', $onlyUserIds),
                static fn (int $id): bool => $id > 0
            )));

            if ($ids === []) {
                return [];
            }

            $placeholders = [];
            foreach ($ids as $index => $id) {
                $name = ':u' . $index;
                $placeholders[] = $name;
                $params[$name] = $id;
            }

            $sql .= ' AND id IN (' . implode(',', $placeholders) . ')';
        }

        $stmt = $this->db->prepare($sql . ' ORDER BY id LIMIT ' . self::MAX_PER_RUN);
        $stmt->execute($params);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return array{status: 'purged'|'protected'|'gone', avatar: bool}
     *   purged: account and avatar removed. protected: kept because it voted in a running edition.
     *   gone: the account no longer qualifies (restored or already removed).
     */
    private function purgeOne(int $userId, string $cutoff): array {
        $this->db->beginTransaction();

        $lock = $this->db->prepare('SELECT avatar FROM users
            WHERE id = :id AND deleted_at IS NOT NULL AND deleted_at <= :cutoff FOR UPDATE');
        $lock->execute([':id' => $userId, ':cutoff' => $cutoff]);
        $avatar = $lock->fetchColumn();

        if ($avatar === false) {
            $this->db->rollBack();
            return ['status' => 'gone', 'avatar' => false];
        }

        // Checked under the row lock and before anything is touched, so a protected account keeps its avatar.
        if (AccountRetention::isProtected($userId, $this->db)) {
            $this->db->rollBack();
            return ['status' => 'protected', 'avatar' => false];
        }

        $avatarRemoved = $this->removeAvatar($avatar === null ? null : (string) $avatar);
        $delete = $this->db->prepare('DELETE FROM users
            WHERE id = :id AND deleted_at IS NOT NULL AND deleted_at <= :cutoff');
        $delete->execute([':id' => $userId, ':cutoff' => $cutoff]);

        if ($delete->rowCount() !== 1) {
            throw new \RuntimeException('Eligible deleted account was not removed.');
        }

        $this->db->commit();
        return ['status' => 'purged', 'avatar' => $avatarRemoved];
    }

    private function removeAvatar(?string $avatar): bool {
        if ($avatar === null || $avatar === '') {
            return false;
        }

        $prefix = '/storage/uploads/avatars/';
        if (!str_starts_with($avatar, $prefix)) {
            return false;
        }

        $filename = substr($avatar, strlen($prefix));
        if (preg_match(self::AVATAR_PATTERN, $filename) !== 1) {
            throw new \RuntimeException('A deleted account has an unexpected avatar filename.');
        }

        $path = $this->avatarDirectory . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path) && !is_link($path)) {
            return false;
        }

        if (!@unlink($path) && (is_file($path) || is_link($path))) {
            throw new \RuntimeException('Unable to delete a deleted account avatar.');
        }

        return true;
    }
}