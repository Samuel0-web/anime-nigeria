<?php
use App\Core\Logger;
use App\Services\HelpService;

/**
 *   GET  /member/api/help/categories
 *   GET  /member/api/help/categories/{slug}
 *   GET  /member/api/help/popular
 *   GET  /member/api/help/search?q=
 *   GET  /member/api/help/articles/{slug}
 *   POST /member/api/help/articles/{slug}/feedback   {helpful: bool, comment?: string}
 *   POST /member/api/help/articles/{slug}/read       (heartbeat; the answer never reveals progress)
 *
 * CSRF is verified by the router. Reads are for any signed-in account; votes and reading time count
 * for role "member" only, so staff browsing never inflates them.
 */
header('Content-Type: application/json');
header('Cache-Control: no-store, no-cache, must-revalidate');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$user = $auth->guest() ? null : $auth->user();

if ($user === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

if (!empty($user['banned_at']) || !empty($user['deleted_at'])) {
    $respond(403, ['success' => false, 'message' => 'Forbidden.']);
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

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$segments = $apiPath ?? [];
$first = $segments[0] ?? null;
$second = $segments[1] ?? null;
$third = $segments[2] ?? null;
$notFound = static fn () => $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
$unavailable = static fn () => $respond(404, ['success' => false, 'message' => 'This article is not available.']);
$isMember = ($user['role'] ?? '') === 'member';

try {
    $help = HelpService::make();

    if ($method === 'GET' && $first === 'categories' && $second === null) {
        $respond(200, ['success' => true, 'items' => $help->categories()]);
    }

    if ($method === 'GET' && $first === 'categories' && $third === null && $second !== null) {
        $data = $help->category($second);
        $data === null ? $respond(404, ['success' => false, 'message' => 'This category is not available.'])
            : $respond(200, ['success' => true] + $data);
    }

    if ($method === 'GET' && $first === 'popular' && $second === null) {
        $respond(200, ['success' => true, 'items' => $help->popular()]);
    }

    if ($method === 'GET' && $first === 'search' && $second === null) {
        $q = $_GET['q'] ?? '';
        $send($help->search(is_string($q) ? $q : ''));
    }

    if ($first === 'articles' && $second !== null && count($segments) <= 3) {
        if ($third === null && $method === 'GET') {
            $article = $help->article($second);

            if ($article === null) {
                $unavailable();
            }

            $respond(200, ['success' => true, 'article' => $article,
                'my_feedback' => $help->myFeedback((int) $user['id'], $second)]);
        }

        if ($third === 'feedback' && $method === 'POST') {
            if (!$isMember) {
                $respond(403, ['success' => false, 'message' => 'Only members can send feedback.']);
            }

            $body = $readJson();
            $send($help->feedback((int) $user['id'], $second, $body['helpful'] ?? null, $body['comment'] ?? null));
        }

        if ($third === 'read' && $method === 'POST') {
            if (!$isMember) {
                $respond(200, ['success' => true]); // staff browsing is simply not counted
            }

            $send($help->heartbeat((int) $user['id'], $second));
        }
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}