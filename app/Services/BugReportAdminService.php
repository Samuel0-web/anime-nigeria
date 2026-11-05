<?php
namespace App\Services;

use App\Database\Database;
use PDO;

/**
 * Admin side of bug reports: list, read, change status, delete, and locate a private screenshot.
 * Admin-only: the API enforces the role, this class assumes it.
 *
 * Status rules (all four statuses are reachable from each other):
 *  - Closed needs a close reason (wont_fix, duplicate, cannot_reproduce); any other status clears it.
 *  - Entering Investigating / Resolved / Closed stamps investigating_at / resolved_at / closed_at (UTC).
 *  - Leaving Closed clears closed_at and close_reason. Leaving Resolved clears resolved_at.
 *  - Reopening is simply Closed or Resolved -> Investigating. Closing again stamps a fresh closed_at, so the
 *    90-day retention period starts over.
 *  - Changing only the reason of an already Closed report keeps closed_at.
 * Timestamps use gmdate(), the same clock BugReportRetentionService compares closed_at against.
 */
final class BugReportAdminService {
    public const PAGE_SIZE = 20;
    public const STATUSES = ['new', 'investigating', 'resolved', 'closed'];
    public const CLOSE_REASONS = ['wont_fix', 'duplicate', 'cannot_reproduce'];

    private const MAX_BULK = 200;
    private const FILE_PATTERN = '/^[a-f0-9]{32}\.(?:png|jpg|webp)$/';
    private const MIMES = ['image/png', 'image/jpeg', 'image/webp'];
    private const STAMPS = ['investigating' => 'investigating_at', 'resolved' => 'resolved_at', 'closed' => 'closed_at'];

    private string $privateDir;

    public function __construct(private PDO $db, private BugReportRetentionService $retention, ?string $privateDir = null) {
        $this->privateDir = rtrim($privateDir ?? (STORAGE_PATH . '/private/bug-reports'), '/\\');
    }

    public static function make(): self {
        $db = Database::connection();

        return new self($db, new BugReportRetentionService($db));
    }

    // =========================================================================
    // READ
    // =========================================================================
    public function list(array $q): array {
        $status = isset($q['status']) && is_string($q['status']) && in_array($q['status'], self::STATUSES, true)
            ? $q['status'] : null;
        $search = isset($q['q']) && is_string($q['q']) ? mb_substr(trim($q['q']), 0, 100) : '';
        $page = max(1, min(1000, (int) ($q['page'] ?? 1)));
        $where = '1 = 1';
        $params = [];

        if ($status !== null) {
            $where .= ' AND r.status = :status';
            $params[':status'] = $status;
        }

        if ($search !== '') {
            $like = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
            
            $or = ["r.description LIKE :q1 ESCAPE '!'", "r.reporter_username LIKE :q2 ESCAPE '!'",
                "r.reported_page LIKE :q3 ESCAPE '!'"];

            $params[':q1'] = $params[':q2'] = $params[':q3'] = $like;
            $digits = ltrim($search, '#');

            if ($digits !== '' && ctype_digit($digits) && strlen($digits) <= 18) {
                $or[] = 'r.id = :qid';
                $params[':qid'] = (int) $digits;
            }

            $where .= ' AND (' . implode(' OR ', $or) . ')';
        }

        $stmt = $this->db->prepare("SELECT r.id, r.status, r.close_reason, r.reporter_username, r.reported_page,
                LEFT(r.description, 200) AS excerpt, r.created_at, r.closed_at,
                (SELECT COUNT(*) FROM bug_report_attachments a WHERE a.report_id = r.id) AS images
            FROM bug_reports r WHERE $where ORDER BY r.id DESC LIMIT :limit OFFSET :offset");

        foreach ($params as $name => $value) {
            $stmt->bindValue($name, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }

        $stmt->bindValue(':limit', self::PAGE_SIZE + 1, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * self::PAGE_SIZE, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return ['success' => true, 'page' => $page, 'has_more' => count($rows) > self::PAGE_SIZE,
            'counts' => $this->statusCounts(),
            'items' => array_map(static fn (array $r): array => [
                'id' => (int) $r['id'], 'status' => $r['status'], 'close_reason' => $r['close_reason'],
                'reporter' => $r['reporter_username'], 'page' => $r['reported_page'], 'excerpt' => $r['excerpt'],
                'images' => (int) $r['images'], 'created_at' => self::iso($r['created_at']),
                'closed_at' => self::iso($r['closed_at']),
            ], array_slice($rows, 0, self::PAGE_SIZE))];
    }

    public function get(int $id): array {
        return $this->present($id) ?? $this->fail('That report no longer exists.', 404);
    }

    /** @return array{path:string,mime:string,size:int}|null null when anything about the request is not valid */
    public function screenshot(int $reportId, int $attachmentId): ?array {
        $stmt = $this->db->prepare('SELECT storage_name, mime_type FROM bug_report_attachments
            WHERE id = :a AND report_id = :r LIMIT 1');
        $stmt->execute([':a' => $attachmentId, ':r' => $reportId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || preg_match(self::FILE_PATTERN, (string) $row['storage_name']) !== 1
            || !in_array($row['mime_type'], self::MIMES, true)) {
            return null;
        }

        $path = $this->privateDir . '/' . $row['storage_name'];

        if (!is_file($path) || is_link($path)) {
            return null;
        }

        return ['path' => $path, 'mime' => $row['mime_type'], 'size' => (int) filesize($path)];
    }

    // =========================================================================
    // WRITE
    // =========================================================================
    public function setStatus(int $id, mixed $status, mixed $reason = null): array {
        $status = is_string($status) ? $status : '';

        if (!in_array($status, self::STATUSES, true)) {
            return $this->invalid(['status' => 'Choose a status.']);
        }

        $reason = is_string($reason) && $reason !== '' ? $reason : null;

        if ($status === 'closed' && !in_array($reason, self::CLOSE_REASONS, true)) {
            return $this->invalid(['close_reason' => 'Choose why this report is being closed.']);
        }

        if ($status !== 'closed') {
            $reason = null;
        }

        $this->db->beginTransaction();

        try {
            $stmt = $this->db->prepare('SELECT status, close_reason FROM bug_reports WHERE id = :id FOR UPDATE');
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($row === false) {
                $this->db->rollBack();

                return $this->fail('That report no longer exists.', 404);
            }

            $from = $row['status'];

            if ($from === $status && $row['close_reason'] === $reason) {
                $this->db->rollBack();

                return $this->present($id) + ['message' => 'Nothing changed.'];
            }

            $set = ['status' => $status, 'close_reason' => $reason];

            if ($from !== $status) {
                if (isset(self::STAMPS[$status])) {
                    $set[self::STAMPS[$status]] = gmdate('Y-m-d H:i:s');
                }

                if ($from === 'resolved') {
                    $set['resolved_at'] = null;
                }

                if ($from === 'closed') {
                    $set['closed_at'] = null;
                }
            }

            $update = $this->db->prepare('UPDATE bug_reports SET ' . implode(', ', array_map(
                static fn (string $c): string => "$c = :$c", array_keys($set))) . ' WHERE id = :__id');

            foreach ($set as $column => $value) {
                $update->bindValue(':' . $column, $value, $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
            }

            $update->bindValue(':__id', $id, PDO::PARAM_INT);
            $update->execute();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            throw $e;
        }

        return $this->present($id) + ['message' => 'Status updated.'];
    }

    /** Irreversible. Screenshot files go first (see BugReportRetentionService::deleteReports). */
    public function delete(mixed $ids): array {
        $ids = $this->ids($ids);

        if (!$ids) {
            return $this->fail('No reports were selected.');
        }

        $r = $this->retention->deleteReports($ids);

        if ($r['deleted'] === 0 && $r['failed']) {
            return $this->fail('Could not delete the reports. Please try again.', 500);
        }

        return ['success' => true, 'deleted' => $r['deleted'], 'missing' => $r['missing'],
            'failed' => count($r['failed']), 'files' => $r['files']];
    }

    // =========================================================================
    // HELPERS
    // =========================================================================
    private function present(int $id): ?array {
        $stmt = $this->db->prepare('SELECT * FROM bug_reports WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($r === false) {
            return null;
        }

        $files = $this->db->prepare('SELECT id, mime_type, size_bytes, width, height FROM bug_report_attachments
            WHERE report_id = :id ORDER BY sort_order');
        $files->execute([':id' => $id]);

        $cleared = true;

        foreach (BugReportRetentionService::DIAGNOSTICS as $column) {
            if ($r[$column] !== null) {
                $cleared = false;
                break;
            }
        }

        $purgeAt = null;

        if ($r['closed_at'] !== null) {
            $purgeAt = (new \DateTimeImmutable($r['closed_at'], new \DateTimeZone('UTC')))
                ->modify('+' . BugReportRetentionService::RETENTION_DAYS . ' days')->format('Y-m-d\TH:i:s\Z');
        }

        return ['success' => true, 'report' => [
            'id' => (int) $r['id'], 'status' => $r['status'], 'close_reason' => $r['close_reason'],
            'reporter' => $r['reporter_username'], 'page' => $r['reported_page'], 'description' => $r['description'],
            'created_at' => self::iso($r['created_at']), 'investigating_at' => self::iso($r['investigating_at']),
            'resolved_at' => self::iso($r['resolved_at']), 'closed_at' => self::iso($r['closed_at']),
            'purge_at' => $purgeAt, 'diagnostics_cleared' => $cleared,
            'diagnostics' => [
                'ip_address' => $r['ip_address'], 'user_agent' => $r['user_agent'], 'device_type' => $r['device_type'],
                'brand' => $r['brand'], 'model' => $r['model'], 'os' => $r['os'], 'os_version' => $r['os_version'],
                'browser' => $r['browser'], 'browser_version' => $r['browser_version'], 'is_bot' => (bool) (int) $r['is_bot'],
                'viewport_width' => self::int($r['viewport_width']), 'viewport_height' => self::int($r['viewport_height']),
                'screen_width' => self::int($r['screen_width']), 'screen_height' => self::int($r['screen_height']),
                'pixel_ratio' => $r['pixel_ratio'] === null ? null : (float) $r['pixel_ratio'],
                'language' => $r['language'], 'timezone' => $r['timezone'], 'touch_points' => self::int($r['touch_points']),
            ],
            'attachments' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'], 'mime_type' => $a['mime_type'], 'size_bytes' => (int) $a['size_bytes'],
                'width' => (int) $a['width'], 'height' => (int) $a['height'],
                'url' => '/admin/api/bug-reports/' . (int) $r['id'] . '/screenshots/' . (int) $a['id'],
            ], $files->fetchAll(PDO::FETCH_ASSOC)),
        ]];
    }

    /** @return array<string,int> */
    private function statusCounts(): array {
        $counts = array_fill_keys(self::STATUSES, 0);

        foreach ($this->db->query('SELECT status, COUNT(*) AS n FROM bug_reports GROUP BY status') as $row) {
            $counts[$row['status']] = (int) $row['n'];
        }

        return $counts;
    }

    /** @return int[] */
    private function ids(mixed $ids): array {
        if (!is_array($ids)) {
            return [];
        }

        $clean = [];

        foreach ($ids as $id) {
            if ((is_int($id) || (is_string($id) && ctype_digit($id))) && (int) $id > 0) {
                $clean[(int) $id] = (int) $id;
            }
        }

        return array_slice(array_values($clean), 0, self::MAX_BULK);
    }

    private static function int(mixed $v): ?int {
        return $v === null ? null : (int) $v;
    }

    private static function iso(?string $utc): ?string {
        return $utc === null ? null : (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    private function invalid(array $errors): array {
        return ['success' => false, 'status' => 422, 'errors' => $errors];
    }

    private function fail(string $message, int $status = 422): array {
        return ['success' => false, 'status' => $status, 'message' => $message];
    }
}