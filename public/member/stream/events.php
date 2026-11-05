<?php
use App\Core\Config;
use App\Core\Logger;
use App\Services\AnnouncementReadService;
use App\Services\AchievementService;
use App\Services\NotificationService;

/**
 * Member event stream (Server-Sent Events).
 *
 *   event: unread       data: {"count": N, "at": <server ms>}            announcements badge
 *   event: notif-count  data: {"count": N, "at": <server ms>}            notifications badge
 *   event: notif-new    id: <notification id>
 *                       data: {"id": "123", "html": "<li ...>", "ts": <unix>}   one new notification
 *   event: achievement-unlocked
 *                       data: {"id","slug","name","desc","art":{"type","value"},"url","ts"}   unlock banner
 *   event: clock        data: {"bucket": N, "at": <server ms>}           opt-in: ?topics=clock
 *
 * "clock" has no database access. `bucket` is floor(unix time / 180): it changes once every three
 * minutes by the wall clock, so the cadence survives the 50-second reconnects. A connection sends
 * the current bucket first, then only when it changes. Pages use it to refresh relative timestamps.
 *
 * Topics (?topics=a,b): unread, notifications, banners, clock. With no ?topics= a member gets
 * "unread,notifications"; any other role gets "unread" only. Pages that pass an explicit
 * list must include "notifications" if they want the bell badge kept live.
 *
 * notifications:
 *   - Sends the member's unread count whenever it changes (new, read, deleted).
 *   - ONLY when ?after=<id> is present (the full Notifications page) it also streams the
 *     member's notifications with id > after, rendered with the page's own row partial.
 *     Without `after` no notification content is ever sent. On an automatic reconnect the
 *     browser sends Last-Event-ID, which is used if it is newer than `after`.
 *   - Everything is read for the authenticated session user. Nothing but `after` is taken from the client.
 *
 * - It holds one PHP worker for up to STREAM_SECONDS; the browser then reconnects.
 * - Set SSE_ENABLED=0 in .env to switch it off (the endpoint answers 204, which
 *   makes EventSource stop reconnecting).
 */
const STREAM_SECONDS = 50;       // then the browser reconnects (EventSource does this itself)
const TICK_SECONDS = 3;          // how often the member's counts are re-read
const CLOCK_TICK_SECONDS = 10;   // clock-only streams do no work, so they tick (and detect a closed tab) less often
const STATE_REFRESH = 15;        // resend unchanged state this often (heartbeat that also self-heals)
const CLOCK_BUCKET_SECONDS = 180;
const NOTIF_BATCH = 20;          // new notification rows sent per tick
const BANNER_BATCH = 5;          // unlock banners sent per tick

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
$isMember = $user !== null && ($user['role'] ?? null) === 'member';

$requested = isset($_GET['topics']) && is_string($_GET['topics'])
    ? explode(',', $_GET['topics'])
    : ['unread', 'notifications', 'banners'];
$topics = array_values(array_intersect(['unread', 'notifications', 'banners', 'clock'], array_map('trim', $requested)));

// Notifications and banners are member features here; admins and moderators use /admin/stream/events.
if (!$isMember) {
    $topics = array_values(array_diff($topics, ['notifications', 'banners']));
}

if (!$topics) {
    http_response_code(400);
    exit;
}

$wantUnread = in_array('unread', $topics, true);
$wantNotifications = in_array('notifications', $topics, true);
$wantClock = in_array('clock', $topics, true);
$wantBanners = in_array('banners', $topics, true);

// Row streaming is opt-in: only when the client says where it is up to.
$afterId = null;

if ($wantNotifications && isset($_GET['after'])) {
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
        $afterId = (int) $lastEventId; // automatic reconnect: do not resend what was delivered
    }
}

$userId = (int) $auth->id();

// PHP holds a lock on the session file for the whole request. Without releasing it,
// this stream would block every other request from the same browser.
session_write_close();

header('Content-Type: text/event-stream; charset=utf-8');
header('Cache-Control: no-cache, no-transform');
header('X-Accel-Buffering: no'); // nginx: do not buffer the stream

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

// Same partial as the page and the list API, so a live row is identical to a loaded one.
$renderRow = static function (array $item): string {
    ob_start();
    require PUBLIC_PATH . '/member/includes/partials/notifications/row.php';

    return (string) ob_get_clean();
};

if (!$write("retry: 5000\n\n")) {
    exit;
}

$reads = $wantUnread ? AnnouncementReadService::make() : null;
$notifications = ($wantNotifications || $wantBanners) ? NotificationService::make() : null;
$tick = ($wantUnread || $wantNotifications || $wantBanners) ? TICK_SECONDS : CLOCK_TICK_SECONDS;
$bannerAfter = 0;
$deadline = time() + STREAM_SECONDS;
$lastCount = null;
$lastSent = 0;
$lastNotifCount = null;
$lastNotifSent = 0;
$lastBucket = null;

while (time() < $deadline) {
    // Taken BEFORE the queries: the page render stamps its own time AFTER its count,
    // so the client can discard any event that was computed before the page rendered.
    $at = (int) round(microtime(true) * 1000);
    $sent = false;
    $ok = true;
    $backlog = false;

    if ($wantUnread) {
        try {
            $count = $reads->unreadCount($userId);
        } catch (\Throwable $e) {
            Logger::error($e);
            break;
        }

        if ($count !== $lastCount || time() - $lastSent >= STATE_REFRESH) {
            $ok = $write("event: unread\ndata: " . json_encode(['count' => $count, 'at' => $at]) . "\n\n");
            $lastCount = $count;
            $lastSent = time();
            $sent = true;
        }
    }

    if ($ok && $wantNotifications) {
        try {
            // New rows first (only on the full page), then the count that includes them.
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
                $notifCount = $notifications->unreadCountLive($userId);

                if ($notifCount !== $lastNotifCount || time() - $lastNotifSent >= STATE_REFRESH) {
                    $ok = $write("event: notif-count\ndata: " . json_encode(['count' => $notifCount, 'at' => $at]) . "\n\n");
                    $lastNotifCount = $notifCount;
                    $lastNotifSent = time();
                    $sent = true;
                }
            }
        } catch (\Throwable $e) {
            Logger::error($e);
            break;
        }
    }

    if ($ok && $wantBanners) {
        try {
            // Unread achievement notifications from the last two minutes. Every new connection starts from
            // 0, so a page opened right after an award (the redirect after registration) still shows it.
            // The browser keeps a list of banners it has shown, so reconnects and page changes never repeat one.
            foreach ($notifications->bannerCandidates($userId, $bannerAfter, BANNER_BATCH) as $row) {
                $bannerAfter = (int) $row['id'];
                $banner = AchievementService::make()->banner((string) $row['meta']);

                if ($banner === null) {
                    continue; // the achievement no longer exists: no banner, the notification itself is untouched
                }

                $payload = json_encode(
                    ['id' => (string) $row['id'], 'ts' => (int) $row['created_ts']] + $banner,
                    JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
                );

                if ($payload === false) {
                    continue;
                }

                $ok = $write("event: achievement-unlocked\ndata: {$payload}\n\n");
                $sent = true;

                if (!$ok) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            Logger::error($e);
            $wantBanners = false; // a banner problem must not take the badge counts down with it
        }
    }

    if ($ok && $wantClock) {
        $bucket = intdiv(time(), CLOCK_BUCKET_SECONDS);

        if ($bucket !== $lastBucket) {
            $ok = $write("event: clock\ndata: " . json_encode(['bucket' => $bucket, 'at' => $at]) . "\n\n");
            $lastBucket = $bucket;
            $sent = true;
        }
    }

    if ($ok && !$sent) {
        $ok = $write(": keep-alive\n\n"); // also how a closed tab is detected
    }

    if (!$ok) {
        break;
    }

    if (!$backlog) {
        sleep($tick); // a full batch means more rows are waiting: go round again straight away
    }
}