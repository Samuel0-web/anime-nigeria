<?php
declare(strict_types=1);

use App\Core\Logger;
use App\Services\AuditService;
use App\Services\PreferencesService;

/**
 * Read-only audit log. Administrators only (role must be exactly "admin").
 * GET /admin/api/audit-logs?q=&action=&resource=&outcome=&from=&to=&page=
 * Filtering, counting and pagination happen in SQL. There is no write, delete or export route.
 */
header('Content-Type: application/json');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$user = $auth->guest() ? null : $auth->user();

if ($user === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

if (($user['role'] ?? '') !== 'admin') {
    AuditService::recordThrottled('audit.access_denied', 'audit_log', null, 'denied',
        ['surface' => 'api'], AuditService::actorFrom($user));
    $respond(403, ['success' => false, 'message' => 'Only administrators can view the audit log.']);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

if (($apiPath ?? []) !== []) {
    $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
}

try {
    $timezone = PreferencesService::make()->timezone((int) $user['id']);
    $service = AuditService::make();
    $parsed = $service->parseFilters($_GET, $timezone);

    if ($parsed['errors']) {
        $respond(422, ['success' => false, 'errors' => $parsed['errors']]);
    }

    $page = isset($_GET['page']) && is_string($_GET['page']) && ctype_digit($_GET['page']) ? (int) $_GET['page'] : 1;
    $respond(200, ['success' => true, 'data' => $service->search($parsed['filters'], $page)]);
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}