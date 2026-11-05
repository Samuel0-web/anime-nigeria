<?php
use App\Core\Logger;
use App\Services\HelpAdminService;

/**
 * Help Centre management. ADMIN ONLY, throughout: moderators get 403 here and are redirected by the page.
 *
 *   GET/POST /categories   PUT /categories/{id}   POST /categories/reorder   DELETE /categories
 *   GET/POST /articles     GET/PUT /articles/{id}   POST /articles/{id}/publish|unpublish
 *   GET /articles/{id}/feedback   DELETE /articles   POST /preview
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
    $respond(403, ['success' => false, 'message' => 'Only administrators can manage the Help Centre.']);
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
    $svc = HelpAdminService::make();

    if ($first === 'categories') {
        if ($second === null) {
            if ($method === 'GET') {
                $send($svc->listCategories());
            }

            if ($method === 'POST') {
                $send($svc->createCategory($readJson()));
            }

            if ($method === 'DELETE') {
                $send($svc->deleteCategories($readJson()['ids'] ?? []));
            }
        } elseif ($second === 'reorder' && $third === null && $method === 'POST') {
            $send($svc->reorderCategories($readJson()['ids'] ?? []));
        } elseif (ctype_digit($second) && $third === null && $method === 'PUT') {
            $send($svc->updateCategory((int) $second, $readJson()));
        }

        $notFound();
    }

    if ($first === 'preview' && $second === null && $method === 'POST') {
        $send($svc->preview($readJson()));
    }

    if ($first === 'articles') {
        if ($second === null) {
            if ($method === 'GET') {
                $send($svc->listArticles($_GET));
            }

            if ($method === 'POST') {
                $send($svc->createArticle($readJson(), (int) $user['id']));
            }

            if ($method === 'DELETE') {
                $send($svc->deleteArticles($readJson()['ids'] ?? []));
            }

            $notFound();
        }

        if (ctype_digit($second) && count($segments) <= 3) {
            $id = (int) $second;

            if ($third === null && $method === 'GET') {
                $send($svc->getArticle($id));
            }

            if ($third === null && $method === 'PUT') {
                $send($svc->saveArticle($id, $readJson()));
            }

            if ($third === 'feedback' && $method === 'GET') {
                $send($svc->feedback($id));
            }

            if ($third === 'publish' && $method === 'POST') {
                $send($svc->publish($id));
            }

            if ($third === 'unpublish' && $method === 'POST') {
                $send($svc->unpublish($id));
            }
        }
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}