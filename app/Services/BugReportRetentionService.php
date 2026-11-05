<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use PDO;

/**
 * Retention for bug reports. Report text, status, close reason and the page the member named are
 * never touched here: only the columns below and the private screenshots.
 *
 * purgeExpired():     closed >= 90 days ago -> clear diagnostics, delete screenshots.
 * anonymizeForUser(): the account is gone -> unlink the reports, then the same clearing, immediately.
 *
 * Both are safe to repeat. A file that is already missing is fine. Files are deleted BEFORE their rows,
 * so a crash leaves rows that the next run finishes, never orphaned files with no record.
 * Screenshots are only ever deleted by a server-generated name (32 hex + png|jpg|webp) inside the
 * private folder, so nothing else on disk can be reached.
 */
final class BugReportRetentionService {
    public const RETENTION_DAYS = 90;
    private const MAX_PER_RUN = 500;
    private const MAX_MANUAL_DELETE = 200;
    private const FILE_PATTERN = '/^[a-f0-9]{32}\.(?:png|jpg|webp)$/';

    /** Everything observed about the reporter's network, browser or device. Cleared together. */
    public const DIAGNOSTICS = [
        'ip_address', 'user_agent', 'device_type', 'brand', 'model', 'os', 'os_version',
        'browser', 'browser_version', 'viewport_width', 'viewport_height', 'screen_width',
        'screen_height', 'pixel_ratio', 'language', 'timezone', 'touch_points',
    ];

    private string $privateDir;

    public function __construct(private PDO $db, ?string $privateDir = null) {
        $this->privateDir = rtrim($privateDir ?? (STORAGE_PATH . '/private/bug-reports'), '/\\');
    }

    public static function make(): self {
        return new self(Database::connection());
    }

    /**
     * @param int|null   $now     UNIX time (tests)
     * @param int[]|null $onlyIds restrict to these reports (tests)
     * @return array{reports:int, files:int, failed:int}
     */
    public function purgeExpired(?int $now = null, ?array $onlyIds = null): array {
        $cutoff = gmdate('Y-m-d H:i:s', ($now ?? time()) - self::RETENTION_DAYS * 86400);
        $result = ['reports' => 0, 'files' => 0, 'failed' => 0];

        foreach ($this->expiredIds($cutoff, $onlyIds) as $id) {
            try {
                $files = $this->purgeOne($id, $cutoff);

                if ($files !== null) {
                    $result['reports']++;
                    $result['files'] += $files;
                }
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }

                Logger::error($e);
                $result['failed']++;
            }
        }

        return $result;
    }

    /**
     * Call this BEFORE the users row is deleted (a hard delete only nulls user_id through the foreign
     * key and would leave the username, IP and files behind). Joins the caller's transaction if one is open.
     *
     * @return array{reports:int, files:int}
     */
    public function anonymizeForUser(int $userId): array {
        if ($userId < 1) {
            throw new \InvalidArgumentException('Invalid user id.');
        }

        $own = !$this->db->inTransaction();

        if ($own) {
            $this->db->beginTransaction();
        }

        try {
            $stmt = $this->db->prepare('SELECT id FROM bug_reports WHERE user_id = :u FOR UPDATE');
            $stmt->execute([':u' => $userId]);
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $files = 0;

            if ($ids) {
                $files = $this->removeAttachments($ids);
                $this->clear('user_id = :u', [':u' => $userId], true);
            }

            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        return ['reports' => count($ids), 'files' => $files];
    }

    /**
     * Manual delete. The endpoint enforces the admin role. Removes the screenshot files first, then the
     * report row (its attachment rows go with it). One transaction per report, so one failure never blocks
     * the rest. A file that is already missing is fine.
     *
     * @param int[] $ids
     * @return array{deleted:int, files:int, failed:int[], missing:int}
     */
    public function deleteReports(array $ids): array {
        $clean = [];

        foreach ($ids as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $clean[(int) $id] = (int) $id;
            }
        }

        $result = ['deleted' => 0, 'files' => 0, 'failed' => [], 'missing' => 0];

        foreach (array_slice(array_values($clean), 0, self::MAX_MANUAL_DELETE) as $id) {
            try {
                $this->db->beginTransaction();
                $lock = $this->db->prepare('SELECT id FROM bug_reports WHERE id = :id FOR UPDATE');
                $lock->execute([':id' => $id]);

                if ($lock->fetchColumn() === false) {
                    $this->db->rollBack();
                    $result['missing']++;
                    continue;
                }

                $files = $this->removeAttachments([$id]);
                $this->db->prepare('DELETE FROM bug_reports WHERE id = :id')->execute([':id' => $id]);
                $this->db->commit();
                $result['deleted']++;
                $result['files'] += $files;
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }

                Logger::error($e);
                $result['failed'][] = $id;
            }
        }

        return $result;
    }

    // -------------------------------------------------------------------------
    /** @return int[] */
    private function expiredIds(string $cutoff, ?array $onlyIds): array {
        $left = implode(' OR ', array_map(static fn (string $c): string => "r.$c IS NOT NULL", self::DIAGNOSTICS));
        $sql = "SELECT r.id FROM bug_reports r
            WHERE r.status = 'closed' AND r.closed_at IS NOT NULL AND r.closed_at <= :cutoff
            AND ($left OR EXISTS (SELECT 1 FROM bug_report_attachments a WHERE a.report_id = r.id))";
        $params = [':cutoff' => $cutoff];

        if ($onlyIds !== null) {
            if (!$onlyIds) {
                return [];
            }

            $names = [];

            foreach (array_values($onlyIds) as $i => $id) {
                $names[] = ':i' . $i;
                $params[':i' . $i] = (int) $id;
            }

            $sql .= ' AND r.id IN (' . implode(',', $names) . ')';
        }

        $stmt = $this->db->prepare($sql . ' ORDER BY r.id LIMIT ' . self::MAX_PER_RUN);
        $stmt->execute($params);

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return int|null files deleted, or null when the report no longer qualifies (reopened meanwhile) */
    private function purgeOne(int $id, string $cutoff): ?int {
        $this->db->beginTransaction();

        // Re-checked under a row lock: a report reopened after the list was read is left alone.
        $lock = $this->db->prepare("SELECT id FROM bug_reports WHERE id = :id AND status = 'closed'
            AND closed_at IS NOT NULL AND closed_at <= :cutoff FOR UPDATE");
        $lock->execute([':id' => $id, ':cutoff' => $cutoff]);

        if ($lock->fetchColumn() === false) {
            $this->db->rollBack();
            return null;
        }

        $files = $this->removeAttachments([$id]);
        $this->clear('id = :id', [':id' => $id], false);
        $this->db->commit();

        return $files;
    }

    /** @param int[] $reportIds @return int files actually deleted */
    private function removeAttachments(array $reportIds): int {
        $marks = implode(',', array_fill(0, count($reportIds), '?'));
        $stmt = $this->db->prepare("SELECT storage_name FROM bug_report_attachments WHERE report_id IN ($marks)");
        $stmt->execute($reportIds);
        $deleted = 0;

        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if ($this->unlinkStored((string) $name)) {
                $deleted++;
            }
        }

        $this->db->prepare("DELETE FROM bug_report_attachments WHERE report_id IN ($marks)")->execute($reportIds);

        return $deleted;
    }

    private function unlinkStored(string $name): bool {
        if (preg_match(self::FILE_PATTERN, $name) !== 1) {
            Logger::error(new \RuntimeException('A bug report attachment has an unexpected storage name; its file was not touched.'));
            return false;
        }

        $path = $this->privateDir . '/' . $name;

        if (!is_file($path) && !is_link($path)) {
            return false; // already gone
        }

        if (!@unlink($path) && file_exists($path)) {
            throw new \RuntimeException('Unable to delete a bug report screenshot.');
        }

        return true;
    }

    private function clear(string $where, array $params, bool $identity): void {
        $set = array_map(static fn (string $c): string => "$c = NULL", self::DIAGNOSTICS);
        $set[] = 'is_bot = 0';

        if ($identity) {
            array_unshift($set, 'user_id = NULL', 'reporter_username = NULL');
        }

        $this->db->prepare('UPDATE bug_reports SET ' . implode(', ', $set) . " WHERE $where")->execute($params);
    }
}