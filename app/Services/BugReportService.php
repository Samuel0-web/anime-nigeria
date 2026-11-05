<?php
namespace App\Services;

use App\Core\Logger;
use App\Database\Database;
use App\Support\ImageUpload;
use PDO;

/**
 * Persists member bug reports.
 *
 * Trust model: identity (user id, username), IP, user agent, device and the time come from the SERVER
 * (the session user and $observed, both supplied by the endpoint). The browser contributes only the
 * description, the page the member names, up to two screenshots, and a small diagnostics object that
 * parseContext() reduces to a fixed set of validated fields. Anything else in it is ignored.
 *
 * Screenshots are validated by their real content (getimagesize, via ImageUpload::inspect), saved under
 * a random server-generated name in storage/private/bug-reports, and never served from a public path.
 *
 * Success is returned only after the report row and every attachment row are committed. If anything
 * fails, the transaction is rolled back and the files written so far are deleted.
 */
final class BugReportService {
    public const MAX_IMAGES = 2;
    public const MAX_IMAGE_BYTES = 2097152; // 2 MB
    public const MIN_DESCRIPTION = 10;
    public const MAX_DESCRIPTION = 3000;
    public const MAX_PAGE = 500;

    private const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    private static ?self $instance = null;
    private \Closure $mover;
    private string $privateDir;

    /** $mover(from, to): bool exists so tests can copy instead of move_uploaded_file. */
    public function __construct(private PDO $db, ?callable $mover = null, ?string $privateDir = null) {
        $this->mover = $mover !== null ? \Closure::fromCallable($mover)
            : static fn (string $from, string $to): bool => move_uploaded_file($from, $to);
        $this->privateDir = $privateDir ?? (STORAGE_PATH . '/private/bug-reports');
    }

    public static function make(): self {
        return self::$instance ??= new self(Database::connection());
    }

    /**
     * @param array $user     the authenticated user row (never read from the request)
     * @param array $input    $_POST
     * @param array $files    $_FILES
     * @param array $observed ['ip' => ?string, 'user_agent' => ?string, 'device' => array] observed by the server
     * @return array{success:bool,status:int,message?:string,errors?:array<string,string>,id?:int}
     */
    public function submit(array $user, array $input, array $files, array $observed): array {
        $userId = (int) ($user['id'] ?? 0);
        $username = trim((string) ($user['username'] ?? ''));

        if ($userId < 1 || $username === '') {
            return ['success' => false, 'status' => 403, 'message' => 'Your account cannot send reports yet.'];
        }

        $errors = [];
        $description = self::cleanDescription($input['description'] ?? null, $errors);
        $page = self::cleanPage($input['page'] ?? null, $errors);
        $uploads = $this->inspectUploads(self::normalizeFiles($files), $errors);

        if ($errors !== []) {
            return ['success' => false, 'status' => 422, 'errors' => $errors,
                'message' => 'Please check your report and try again.'];
        }

        $context = self::parseContext($input['context'] ?? null);
        $device = is_array($observed['device'] ?? null) ? $observed['device'] : [];
        $ip = $observed['ip'] ?? null;
        $ip = is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
        $stored = [];

        try {
            foreach ($uploads as $order => $upload) {
                $stored[] = $this->storeUpload($upload, $order);
            }

            $this->db->beginTransaction();

            $stmt = $this->db->prepare("INSERT INTO bug_reports
                    (user_id, reporter_username, reported_page, description, ip_address, user_agent,
                     device_type, brand, model, os, os_version, browser, browser_version, is_bot,
                     viewport_width, viewport_height, screen_width, screen_height, pixel_ratio,
                     language, timezone, touch_points)
                VALUES
                    (:user_id, :username, :page, :description, :ip, :ua,
                     :device_type, :brand, :model, :os, :os_version, :browser, :browser_version, :is_bot,
                     :vw, :vh, :sw, :sh, :ratio, :language, :timezone, :touch)");
            $stmt->execute([
                ':user_id'         => $userId,
                ':username'        => $username,
                ':page'            => $page,
                ':description'     => $description,
                ':ip'              => $ip,
                ':ua'              => self::cut($observed['user_agent'] ?? null, 500),
                ':device_type'     => self::cut($device['device_type'] ?? null, 50),
                ':brand'           => self::cut($device['brand'] ?? null, 100),
                ':model'           => self::cut($device['model'] ?? null, 100),
                ':os'              => self::cut($device['os'] ?? null, 100),
                ':os_version'      => self::cut($device['os_version'] ?? null, 100),
                ':browser'         => self::cut($device['browser'] ?? null, 100),
                ':browser_version' => self::cut($device['browser_version'] ?? null, 100),
                ':is_bot'          => (int) !empty($device['is_bot']),
                ':vw'              => $context['viewport_width'],
                ':vh'              => $context['viewport_height'],
                ':sw'              => $context['screen_width'],
                ':sh'              => $context['screen_height'],
                ':ratio'           => $context['pixel_ratio'],
                ':language'        => $context['language'],
                ':timezone'        => $context['timezone'],
                ':touch'           => $context['touch_points'],
            ]);

            $reportId = (int) $this->db->lastInsertId();

            $attach = $this->db->prepare("INSERT INTO bug_report_attachments
                    (report_id, sort_order, storage_name, mime_type, size_bytes, width, height)
                VALUES (:report, :sort, :name, :mime, :size, :width, :height)");

            foreach ($stored as $file) {
                $attach->execute([':report' => $reportId, ':sort' => $file['order'], ':name' => $file['name'],
                    ':mime' => $file['mime'], ':size' => $file['size'], ':width' => $file['width'],
                    ':height' => $file['height']]);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            foreach ($stored as $file) {
                @unlink($file['path']);
            }

            Logger::error($e);

            return ['success' => false, 'status' => 500,
                'message' => 'We could not save your report. Please try again.'];
        }

        $this->notifyAdmins($reportId, $username, $description);

        return ['success' => true, 'status' => 200, 'id' => $reportId];
    }

    /** One notification per admin, only after the report and its attachments are committed. Never throws. */
    private function notifyAdmins(int $reportId, string $username, string $description): void {
        $excerpt = mb_substr(trim((string) preg_replace('/\s+/u', ' ', $description)), 0, 140);

        NotificationService::sendToRole('admin', 'bug_report', 'New bug report',
            '@' . $username . ': ' . $excerpt, '/admin/bug-reports?report=' . $reportId, 'Open report');
    }

    // =========================================================================
    // Input cleaning (public + pure, so bin/bug-reports-verify.php can test them)
    // =========================================================================
    /** @param array<string,string> $errors */
    public static function cleanDescription(mixed $value, array &$errors): string {
        $raw = is_string($value) ? str_replace(["\r\n", "\r"], "\n", $value) : '';

        if ($raw !== '' && !mb_check_encoding($raw, 'UTF-8')) {
            $errors['description'] = 'The description contains characters we cannot read.';
            return '';
        }

        // Control characters out (newline and tab stay); format characters such as emoji joiners stay.
        $text = trim((string) preg_replace('/[^\P{Cc}\n\t]/u', '', $raw));
        $compact = (string) preg_replace('/\s+/u', '', $text);
        $letters = preg_match_all('/[\p{L}\p{N}]/u', $text);
        $distinct = count(array_unique(preg_split('//u', mb_strtolower($compact), -1, PREG_SPLIT_NO_EMPTY) ?: []));

        if (mb_strlen($text) < self::MIN_DESCRIPTION || $letters < 8 || $distinct < 4) {
            $errors['description'] = 'Please describe what happened in a little more detail.';
            return '';
        }

        if (mb_strlen($text) > self::MAX_DESCRIPTION) {
            $errors['description'] = 'The description must not exceed ' . number_format(self::MAX_DESCRIPTION) . ' characters.';
            return '';
        }

        return $text;
    }

    /** The page the member says the problem was on. Free text, stored as plain text and escaped on display. */
    public static function cleanPage(mixed $value, array &$errors): ?string {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        if (!mb_check_encoding($value, 'UTF-8')) {
            $errors['page'] = 'The page contains characters we cannot read.';
            return null;
        }

        $page = trim((string) preg_replace('/\p{Cc}+/u', '', $value));

        if (mb_strlen($page) > self::MAX_PAGE) {
            $errors['page'] = 'The page must not exceed ' . self::MAX_PAGE . ' characters.';
            return null;
        }

        return $page === '' ? null : $page;
    }

    /**
     * Reduces the browser's diagnostics object to a fixed set of validated fields. Never throws: a bad or
     * missing value becomes null and the report is still accepted. Account, IP, role and time claims in
     * the object are not read at all.
     *
     * @return array{viewport_width:?int,viewport_height:?int,screen_width:?int,screen_height:?int,pixel_ratio:?float,language:?string,timezone:?string,touch_points:?int}
     */
    public static function parseContext(mixed $raw): array {
        $out = ['viewport_width' => null, 'viewport_height' => null, 'screen_width' => null,
            'screen_height' => null, 'pixel_ratio' => null, 'language' => null, 'timezone' => null,
            'touch_points' => null];

        if (!is_string($raw) || $raw === '' || strlen($raw) > 2000) {
            return $out;
        }

        $data = json_decode($raw, true, 4);

        if (!is_array($data)) {
            return $out;
        }

        $int = static function (mixed $v, int $min, int $max): ?int {
            if (!is_int($v) && !is_float($v)) {
                return null;
            }

            $n = (int) round($v);

            return is_finite((float) $v) && $n >= $min && $n <= $max ? $n : null;
        };
        $dim = static fn (mixed $v): ?int => $int($v, 1, 20000);

        $out['viewport_width'] = $dim($data['viewport']['width'] ?? null);
        $out['viewport_height'] = $dim($data['viewport']['height'] ?? null);
        $out['screen_width'] = $dim($data['screen']['width'] ?? null);
        $out['screen_height'] = $dim($data['screen']['height'] ?? null);
        $out['touch_points'] = $int($data['touchPoints'] ?? null, 0, 50);

        $ratio = $data['pixelRatio'] ?? null;

        if ((is_int($ratio) || is_float($ratio)) && is_finite((float) $ratio) && $ratio >= 0.1 && $ratio <= 10) {
            $out['pixel_ratio'] = round((float) $ratio, 2);
        }

        $language = $data['language'] ?? null;

        if (is_string($language) && preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8}){0,3}$/', $language)) {
            $out['language'] = $language;
        }

        $timezone = $data['timezone'] ?? null;

        if (is_string($timezone) && preg_match('/^[A-Za-z0-9_+\-\/]{1,64}$/', $timezone)) {
            $out['timezone'] = $timezone;
        }

        return $out;
    }

    // =========================================================================
    // Uploads
    // =========================================================================
    /** Turns $_FILES['images'] (one file or images[]) into a flat list, skipping empty slots. */
    public static function normalizeFiles(array $files): array {
        $field = $files['images'] ?? null;

        if (!is_array($field) || !isset($field['error'])) {
            return [];
        }

        if (!is_array($field['error'])) {
            $field = array_map(static fn (mixed $v): array => [$v], $field);
        }

        $list = [];

        foreach ($field['error'] as $i => $error) {
            if ($error === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $list[] = ['name' => (string) ($field['name'][$i] ?? ''), 'tmp_name' => (string) ($field['tmp_name'][$i] ?? ''),
                'error' => (int) $error, 'size' => (int) ($field['size'][$i] ?? 0)];
        }

        return $list;
    }

    /** @return list<array{tmp_name:string,mime:string,ext:string,width:int,height:int}> */
    private function inspectUploads(array $files, array &$errors): array {
        if (count($files) > self::MAX_IMAGES) {
            $errors['images'] = 'You can attach up to ' . self::MAX_IMAGES . ' images.';
            return [];
        }

        $inspector = new ImageUpload('bug-reports', self::MAX_IMAGE_BYTES);
        $accepted = [];

        foreach ($files as $file) {
            $problem = $inspector->inspect($file);

            if ($problem !== null) {
                $errors['images'] = $problem;
                return [];
            }

            $info = @getimagesize($file['tmp_name']);
            $mime = is_array($info) ? (string) ($info['mime'] ?? '') : '';

            if (!isset(self::IMAGE_TYPES[$mime])) {
                $errors['images'] = 'Only PNG, JPG and WebP images are allowed.';
                return [];
            }

            $accepted[] = ['tmp_name' => $file['tmp_name'], 'mime' => $mime, 'ext' => self::IMAGE_TYPES[$mime],
                'width' => (int) $info[0], 'height' => (int) $info[1]];
        }

        return $accepted;
    }

    /** @return array{path:string,name:string,order:int,mime:string,size:int,width:int,height:int} */
    private function storeUpload(array $upload, int $order): array {
        if (!is_dir($this->privateDir) && !mkdir($this->privateDir, 0750, true) && !is_dir($this->privateDir)) {
            throw new \RuntimeException('Cannot create the private bug report directory.');
        }

        $name = bin2hex(random_bytes(16)) . '.' . $upload['ext'];
        $path = $this->privateDir . '/' . $name;

        if (!($this->mover)($upload['tmp_name'], $path)) {
            throw new \RuntimeException('Unable to store a bug report screenshot.');
        }

        @chmod($path, 0640);

        return ['path' => $path, 'name' => $name, 'order' => $order, 'mime' => $upload['mime'],
            'size' => (int) filesize($path), 'width' => $upload['width'], 'height' => $upload['height']];
    }

    private static function cut(mixed $value, int $max): ?string {
        if (!is_string($value) || $value === '') {
            return null;
        }

        $clean = trim((string) preg_replace('/\p{Cc}+/u', '', $value));

        return $clean === '' ? null : mb_substr($clean, 0, $max);
    }
}