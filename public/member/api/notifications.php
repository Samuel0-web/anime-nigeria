<?php
use App\Core\Logger;
use App\Services\NotificationService;

/**
 * Member notifications API. Always scoped to the authenticated member.
 *
 *   GET    /member/api/notifications?type=<key>&cursor=<id>   one batch of rendered rows
 *   DELETE /member/api/notifications/{id}                     delete one
 *   DELETE /member/api/notifications   {"ids": [1, 2, 3]}     delete several (max 100)
 *
 * Ids that are not this member's (or already gone) are ignored, never revealed.
 * Nothing here marks anything read: that only happens when the page is opened.
 */
header('Content-Type: application/json');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if (!in_array($method, ['GET', 'DELETE'], true)) {
    header('Allow: GET, DELETE');
    $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
}

if ($auth->guest()) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

$user = $auth->user();

if ($user === null || ($user['role'] ?? null) !== 'member') {
    $respond(403, ['success' => false, 'message' => 'Forbidden.']);
}

$userId = (int) $user['id'];
$bufferLevel = ob_get_level();
$segments = (array) ($apiPath ?? []); // set by public/router.php

try {
    $service = NotificationService::make();

    // ---- GET: one batch ---------------------------------------------------
    if ($method === 'GET') {
        // GET /member/api/notifications/recent: the header dropdown's items. Read only.
        if ($segments === ['recent']) {
            $html = '';

            foreach ($service->recent($userId, 4) as $notif) {
                ob_start();
                require PUBLIC_PATH . '/member/includes/partials/notifications/dropdown-item.php';
                $html .= (string) ob_get_clean();
            }

            $unread = $service->unreadCount($userId);

            $respond(200, [
                'success' => true,
                'html'    => $html,
                'unread'  => $unread,
                'at'      => (int) round(microtime(true) * 1000), // stamped AFTER the count
            ]);
        }

        if ($segments !== []) {
            $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
        }

        $type = $_GET['type'] ?? null;

        if ($type === '' || $type === 'all') {
            $type = null;
        }

        if ($type !== null && (!is_string($type) || !isset(NotificationService::typesFor('member')[$type]))) {
            $respond(400, ['success' => false, 'message' => 'Invalid category.']);
        }

        $cursor = null;

        if (isset($_GET['cursor'])) {
            $cursor = is_string($_GET['cursor']) ? NotificationService::parseCursor($_GET['cursor']) : null;

            if ($cursor === null) {
                $respond(400, ['success' => false, 'message' => 'Invalid cursor.']);
            }
        }

        $batch = $service->page($userId, $type, $cursor, 'member');
        $html = '';

        foreach ($batch['items'] as $item) {
            ob_start();
            require PUBLIC_PATH . '/member/includes/partials/notifications/row.php';
            $html .= (string) ob_get_clean();
        }

        $respond(200, [
            'success'     => true,
            'html'        => $html,
            'count'       => count($batch['items']),
            'has_more'    => $batch['has_more'],
            'next_cursor' => $batch['next_cursor'],
        ]);
    }

    // ---- DELETE: one or many ----------------------------------------------
    if (count($segments) > 1) {
        $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
    }

    if (count($segments) === 1) {
        if (!ctype_digit($segments[0]) || (int) $segments[0] < 1) {
            $respond(400, ['success' => false, 'message' => 'Invalid notification.']);
        }

        $ids = [(int) $segments[0]];
    } else {
        $input = json_decode((string) file_get_contents('php://input'), true);
        $ids = is_array($input) ? ($input['ids'] ?? null) : null;

        if (!is_array($ids) || $ids === [] || count($ids) > 100) {
            $respond(400, ['success' => false, 'message' => 'Select between 1 and 100 notifications.']);
        }

        foreach ($ids as $id) {
            if (!(is_int($id) || (is_string($id) && ctype_digit($id))) || (int) $id < 1) {
                $respond(400, ['success' => false, 'message' => 'Invalid notification ids.']);
            }
        }
    }

    $deleted = $service->deleteMany($userId, $ids);
    $unread = $service->unreadCount($userId);

    $respond(200, [
        'success' => true,
        'deleted' => $deleted,
        'unread'  => $unread,
        'at'      => (int) round(microtime(true) * 1000), // stamped AFTER the count, like the announcements stream
    ]);
} catch (\Throwable $e) {
    while (ob_get_level() > $bufferLevel) {
        ob_end_clean();
    }

    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}