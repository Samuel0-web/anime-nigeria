<?php
use App\Core\Logger;
use App\Database\Database;
use App\Security\Device;
use App\Services\BugReportService;
use App\Services\RateLimiter;

/**
 * Member bug reports.
 *
 *   POST /member/api/bug-reports   multipart/form-data: page, description, context (JSON), images[] (max 2)
 *
 * CSRF is verified by the router. Identity, IP, user agent and device are taken from the session and the
 * request here, never from the form. Admin access to reports lives in the admin API, not here.
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

if (($apiPath ?? []) !== []) {
    $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
}

if ($auth->guest()) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

$user = $auth->user();

if ($user === null || !empty($user['banned_at']) || !empty($user['deleted_at'])) {
    $respond(403, ['success' => false, 'message' => 'Forbidden.']);
}

// The body was larger than post_max_size: PHP discards it, so $_POST and $_FILES both arrive empty.
if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $respond(413, ['success' => false, 'message' => 'Your report is too large. Try smaller screenshots.']);
}

try {
    $limiter = new RateLimiter(Database::connection(), (int) $user['id']);

    if ($limiter->tooManyAttempts('bug_report')) {
        $respond(429, ['success' => false, 'retry_after' => $limiter->remainingSeconds('bug_report'),
            'message' => 'You have sent several reports recently. Please try again in '
                . $limiter->remainingTime('bug_report') . '.']);
    }

    $result = BugReportService::make()->submit($user, $_POST, $_FILES, [
        'ip'         => $_SERVER['REMOTE_ADDR'] ?? null,
        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? null,
        'device'     => Device::detect(),
    ]);

    if (!empty($result['success'])) {
        $limiter->hit('bug_report'); // counted only once the report is safely stored
        $respond(200, ['success' => true]);
    }

    $status = (int) ($result['status'] ?? 422);
    unset($result['status']);
    $respond($status, $result);
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}