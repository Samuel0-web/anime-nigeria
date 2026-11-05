<?php
use App\Core\Config;
use App\Core\Logger;
use App\Services\NotificationService;

/**
 * Admin / moderator event stream (Server-Sent Events). Same wire format as the
 * member stream's notifications topic:
 *
 *   event: notif-count  data: {"count": N, "at": <server ms>}
 *   event: notif-new    id: <notification id>
 *                       data: {"id": "123", "html": "<li ...>", "ts": <unix>}
 *
 * - Only admins and moderators; everyone else gets 403. Members use /member/stream/events.
 * - Everything is read for the authenticated session user. Nothing but ?after=<id> is taken
 *   from the client, and rows are only sent when `after` is present (the full admin
 *   Notifications page). On an automatic reconnect Last-Event-ID is used if it is newer.
 * - One PHP worker for up to STREAM_SECONDS, then the browser reconnects.
 * - SSE_ENABLED=0 answers 204 (EventSource then stops reconnecting).
 */
const STREAM_SECONDS = 50;
const TICK_SECONDS = 3;
const STATE_REFRESH = 15;
const NOTIF_BATCH = 20;

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    exit;
}

if (!empty($apiPath)) {
    http_response_code(404);
    exit;
}

if ((string) Config::get('SSE_ENABLED', '1') === '0') {
    http_response_code(204);
    exit;
}

if (!$auth->check()) {
    http_response_code(401);
    exit;
}

$user = $auth->user();

if ($user === null || !in_array($user['role'] ?? null, ['admin', 'moderator'], true)) {
    http_response_code(403);
    exit;
}

$afterId = null;

if (isset($_GET['after'])) {
    $rawAfter = $_GET['after'];

    if (!is_string($rawAfter) || !ctype_digit($rawAfter) || strlen($rawAfter) > 18) {
        http_response_code(400);
        exit;
    }

    $afterId = (int) $rawAfter;
    $lastEventId = $_SERVER['HTTP_LAST_EVENT_ID'] ?? '';

    if (is_string($lastEventId) && ctype_digit($lastEventId) && strlen($lastEventId) <= 18
        && (int) $lastEventId > $afterId
    ) {
        $afterId = (int) $lastEventId;
    }
}

$userId = (int) $auth->id();
$rowPartial = PUBLIC_PATH . '/admin/partials/notifications/row.php';

if (!is_file($rowPartial)) {
    $afterId = null; // the admin row partial is not there yet: counts only
}

session_write_close();

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('X-Accel-Buffering: no');

@ini_set('zlib.output_compression', '0');
while (ob_get_level() > 0) {
    @ob_end_flush();
}

set_time_limit(0);

$write = static function (string $chunk): bool {
    echo $chunk;
    @flush();

    return connection_aborted() === 0;
};

$renderRow = static function (array $item) use ($rowPartial): string {
    ob_start();
    require $rowPartial;

    return (string) ob_get_clean();
};

if (!$write("retry: 5000\n\n")) {
    exit;
}

$notifications = NotificationService::make();
$deadline = time() + STREAM_SECONDS;
$lastCount = null;
$lastSent = 0;

while (time() < $deadline) {
    $at = (int) round(microtime(true) * 1000); // before the queries, like the member stream
    $sent = false;
    $ok = true;
    $backlog = false;

    try {
        if ($afterId !== null) {
            $rows = $notifications->since($userId, $afterId, NOTIF_BATCH);
            $backlog = count($rows) === NOTIF_BATCH;

            foreach ($rows as $item) {
                $payload = json_encode(
                    ['id' => $item['id'], 'html' => $renderRow($item), 'ts' => $item['ts']],
                    JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                );

                $afterId = (int) $item['id'];

                if ($payload === false) {
                    continue;
                }

                $ok = $write("id: {$item['id']}\nevent: notif-new\ndata: {$payload}\n\n");
                $sent = true;

                if (!$ok) {
                    break;
                }
            }
        }

        if ($ok) {
            $count = $notifications->unreadCountLive($userId);

            if ($count !== $lastCount || time() - $lastSent >= STATE_REFRESH) {
                $ok = $write("event: notif-count\ndata: " . json_encode(['count' => $count, 'at' => $at]) . "\n\n");
                $lastCount = $count;
                $lastSent = time();
                $sent = true;
            }
        }
    } catch (\Throwable $e) {
        Logger::error($e);
        break;
    }

    if ($ok && !$sent) {
        $ok = $write(": keep-alive\n\n");
    }

    if (!$ok) {
        break;
    }

    if (!$backlog) {
        sleep(TICK_SECONDS);
    }
}