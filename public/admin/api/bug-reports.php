<?php
use App\Core\Logger;
use App\Services\BugReportAdminService;

/**
 * Bug report management. ADMIN ONLY, throughout.
 *
 *   GET /  (list)                       DELETE /  (body: ids)
 *   GET /{id}                           POST /{id}/status  (body: status, close_reason)
 *   GET /{id}/screenshots/{attachmentId}   the image itself, from private storage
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
    $respond(403, ['success' => false, 'message' => 'Only administrators can manage bug reports.']);
}

$readJson = static function (): array {
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
};

$send = static function (array $result) use ($respond): never {
    if (!empty($result['success'])) {
        $respond(200, $result);
    }

    $respond((int) ($result['status'] ?? 422), $result);
};

$method = $_SERVER['REQUEST_METHOD'];
$segments = $apiPath ?? [];
$first = $segments[0] ?? null;
$second = $segments[1] ?? null;
$third = $segments[2] ?? null;
$notFound = static fn () => $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);

try {
    $svc = BugReportAdminService::make();

    if ($first === null) {
        if ($method === 'GET') {
            $send($svc->list($_GET));
        }

        if ($method === 'DELETE') {
            $send($svc->delete($readJson()['ids'] ?? []));
        }

        $notFound();
    }

    if (ctype_digit($first) && (int) $first > 0 && count($segments) <= 3) {
        $id = (int) $first;

        if ($second === null && $method === 'GET') {
            $send($svc->get($id));
        }

        if ($second === 'status' && $third === null && $method === 'POST') {
            $in = $readJson();
            $send($svc->setStatus($id, $in['status'] ?? null, $in['close_reason'] ?? null));
        }

        if ($second === 'screenshots' && $third !== null && ctype_digit($third) && $method === 'GET') {
            $file = $svc->screenshot($id, (int) $third);

            if ($file === null) {
                $respond(404, ['success' => false, 'message' => 'Screenshot not found.']);
            }

            http_response_code(200);
            header('Content-Type: ' . $file['mime']);
            header('Content-Length: ' . $file['size']);
            header('Content-Disposition: inline');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, no-store');
            readfile($file['path']);
            exit;
        }
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}