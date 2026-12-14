<?php
use App\Core\Logger;
use App\Services\Anca\AncaAccess;
use App\Services\Anca\AncaCategoryService;
use App\Services\Anca\AncaEditionService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

// The router has already verified the CSRF token for non-GET methods. Reading needs VIEW; every write is
// checked again inside the services (SETUP, administrators only), so a moderator is refused server-side.
$user = $auth->guest() ? null : $auth->user();

if ($user === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

if (!AncaAccess::allows($user, AncaAccess::VIEW)) {
    $respond(403, ['success' => false, 'message' => 'You do not have permission to view the Community Awards.']);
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
$notFound = static fn () => $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);

$resource = $segments[0] ?? null;
$id = $segments[1] ?? null;
$sub = $segments[2] ?? null;
$extra = $segments[3] ?? null;

try {
    if (count($segments) > 4 || ($id !== null && !ctype_digit($id))) {
        $notFound();
    }

    $canManage = AncaAccess::allows($user, AncaAccess::SETUP);

    // ---- /editions ----------------------------------------------------------------------------
    if ($resource === 'editions') {
        $editions = AncaEditionService::make();

        if ($id === null) {
            if ($method === 'GET') {
                $respond(200, ['success' => true, 'can_manage' => $canManage, 'items' => $editions->list()]);
            }

            if ($method === 'POST') {
                $send($editions->create($readJson(), $user));
            }

            $notFound();
        }

        $editionId = (int) $id;

        if ($sub === null) {
            if ($method === 'GET') {
                $edition = $editions->get($editionId);
                $edition === null
                    ? $respond(404, ['success' => false, 'message' => 'Edition not found.'])
                    : $respond(200, ['success' => true, 'can_manage' => $canManage, 'edition' => $edition]);
            }

            if ($method === 'PUT') {
                $send($editions->update($editionId, $readJson(), $user));
            }
        }

        if ($sub === 'periods' && $extra !== null && $method === 'PUT') {
            $send($editions->savePeriod($editionId, $extra, $readJson(), $user));
        }

        if ($sub === 'checklist' && $extra === null && $method === 'GET') {
            $send($editions->checklist($editionId));
        }

        if ($sub === 'start-nominations' && $extra === null && $method === 'POST') {
            $send($editions->startNominations($editionId, $user));
        }

        if ($sub === 'categories') {
            $categories = AncaCategoryService::make();

            if ($extra === null && $method === 'GET') {
                $send($categories->list($editionId));
            }

            if ($extra === null && $method === 'POST') {
                $send($categories->create($editionId, $readJson(), $user));
            }

            if ($extra === 'order' && $method === 'PUT') {
                $body = $readJson();
                $send($categories->reorder($editionId, $body['ids'] ?? [], $user));
            }
        }

        $notFound();
    }

    // ---- /categories/{id} ---------------------------------------------------------------------
    if ($resource === 'categories' && $id !== null && $sub === null) {
        $categories = AncaCategoryService::make();

        if ($method === 'PUT') {
            $send($categories->update((int) $id, $readJson(), $user));
        }

        if ($method === 'DELETE') {
            $send($categories->delete((int) $id, $user));
        }
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}