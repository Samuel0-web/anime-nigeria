<?php
use App\Core\Logger;
use App\Services\Awards\DashboardService;
use App\Services\Awards\EditionService;
use App\Services\Awards\PhaseService;
use App\Services\Awards\CategoryService;
use App\Services\Awards\CatalogueService;
use App\Services\Awards\ShortlistService;
use App\Services\Awards\NominationReviewService;
use App\Services\ProtectedChangeService;
use App\Services\Awards\ResultsService;
use App\Services\Awards\RunoffService;
use App\Services\Awards\VotingService;
use App\Services\Awards\WinnersService;
use App\Services\Awards\CommunityPickService;
use App\Services\Awards\HistoryService;
use App\Services\Awards\CommsReport;
use App\Services\Awards\ArchiveService;
use App\Services\SystemConfigService;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

// Authentication and role are enforced here, not just hidden in the UI. The router has already
// verified the CSRF token for non-GET methods. Admins and moderators have the same Awards access
// (the services check it again through Guard::staff).
$user = $auth->guest() ? null : $auth->user();

if ($user === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

if (!in_array((string) ($user['role'] ?? ''), ['admin', 'moderator'], true)) {
    $respond(403, ['success' => false, 'message' => 'You do not have permission to manage the Anime Awards.']);
}

$readJson = static function (): array {
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
};

// A category is sent as multipart: its fields as one JSON `payload` (so numbers, booleans and the nested
// filter keep their types) plus an optional `image` file.
$readPayload = static function (): array {
    $decoded = json_decode((string) ($_POST['payload'] ?? ''), true);
    return is_array($decoded) ? $decoded : [];
};

// Services return Result arrays: success, or a failure with its own HTTP status and field errors.
$send = static function (array $result) use ($respond): never {
    if (!empty($result['success'])) {
        $respond(200, $result);
    }

    $respond((int) ($result['status'] ?? 422), $result);
};

$stepUpToken = isset($_SERVER['HTTP_X_STEP_UP_TOKEN']) && is_string($_SERVER['HTTP_X_STEP_UP_TOKEN'])
    ? trim($_SERVER['HTTP_X_STEP_UP_TOKEN']) : null;

// A protected (step-up) action: same pattern as system-config.php. The step-up grant is claimed, prepare runs,
// then commit runs in a transaction that also writes the one audit row for $action.
$protect = static function (string $scope, string $action, int $editionId, callable $prepare, callable $commit,
    callable $view, ?callable $settle = null) use ($auth, $user, $stepUpToken, $respond): never {
    $session = $auth->currentLoginSession();

    if ($session === null) {
        $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
    }

    try {
        $result = ProtectedChangeService::make()->execute($user, (int) $session['id'], $scope, $stepUpToken, $action,
            'anaa_edition', (string) $editionId, $prepare, $commit);
    } finally {
        // Runs after the transaction has ended either way (used to clean up files of a failed attempt).
        $settle !== null && $settle();
    }

    if (!empty($result['success'])) {
        $respond(200, ['success' => true, 'notification' => $result['notification'] ?? null, 'data' => $view()]);
    }

    $payload = ['success' => false];

    foreach (['code', 'message', 'errors'] as $key) {
        if (isset($result[$key])) {
            $payload[$key] = $result[$key];
        }
    }

    $respond((int) ($result['status'] ?? 422), $payload);
};

$method = $_SERVER['REQUEST_METHOD'];
$segments = $apiPath ?? [];
$notFound = static fn () => $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);

try {
    // ---- /overview --------------------------------------------------------------------------
    if ($segments === ['overview'] && $method === 'GET') {
        $respond(200, ['success' => true] + DashboardService::make()->overview());
    }

    // ---- /phases and /history (read-only; totals are built for admins only) ------------
    if ($segments === ['phases'] && $method === 'GET') {
        $send(HistoryService::make()->phases($user));
    }

    if ($segments === ['history'] && $method === 'GET') {
        $send(HistoryService::make()->history($user));
    }

    if ($segments === ['communications'] && $method === 'GET') {
        $send(CommsReport::make()->view($user));
    }

    if ($segments === ['communications', 'limits']) {
        if (($user['role'] ?? '') !== 'admin') {
            $respond(403, ['success' => false, 'message' => 'Only administrators can change ANAA mail limits.']);
        }

        $session = $auth->currentLoginSession();

        if ($session === null) {
            $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
        }

        $service = SystemConfigService::make();

        if ($method === 'PUT') {
            $body = $readJson();
            $result = ProtectedChangeService::make()->execute(
                $user,
                (int) $session['id'],
                'anaa.mail_limits.update',
                $stepUpToken,
                'anaa.mail_limits.updated',
                'anaa_edition',
                'communications',
                static fn () => $service->prepareMailLimitsUpdate($body),
                static fn (array $context) => $service->commitMailLimitsUpdate($context, (int) $user['id'])
            );

            if (!empty($result['success'])) {
                $respond(200, ['success' => true, 'notification' => $result['notification'] ?? null,
                    'data' => CommsReport::make()->view($user)]);
            }

            $payload = ['success' => false];
            foreach (['code', 'message', 'errors'] as $key) {
                if (isset($result[$key])) {
                    $payload[$key] = $result[$key];
                }
            }
            $respond((int) ($result['status'] ?? 422), $payload);
        }

        if ($method === 'DELETE') {
            $result = ProtectedChangeService::make()->execute(
                $user,
                (int) $session['id'],
                'anaa.mail_limits.reset',
                $stepUpToken,
                'anaa.mail_limits.reset',
                'anaa_edition',
                'communications',
                static fn () => $service->prepareMailLimitsReset(),
                static fn () => $service->commitMailLimitsReset()
            );

            if (!empty($result['success'])) {
                $respond(200, ['success' => true, 'notification' => $result['notification'] ?? null,
                    'data' => CommsReport::make()->view($user)]);
            }

            $payload = ['success' => false];
            foreach (['code', 'message', 'errors'] as $key) {
                if (isset($result[$key])) {
                    $payload[$key] = $result[$key];
                }
            }
            $respond((int) ($result['status'] ?? 422), $payload);
        }

        header('Allow: GET, PUT, DELETE');
        $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
    }

    // ---- /editions ------------------------------------------------------------
    if (($segments[0] ?? null) === 'editions') {
        $id = $segments[1] ?? null;
        $sub = $segments[2] ?? null;
        $extra = $segments[3] ?? null;

        if (count($segments) > 4 || ($id !== null && !ctype_digit($id))) {
            $notFound();
        }

        $editions = EditionService::make();

        if ($id === null) {
            if ($method === 'GET') {
                $respond(200, ['success' => true, 'items' => $editions->list()]);
            }

            if ($method === 'POST') {
                $send($editions->create($readJson(), $user));
            }

            $notFound();
        }

        $id = (int) $id;

        if ($sub === null) {
            if ($method === 'GET') {
                $edition = $editions->get($id);
                $edition === null
                    ? $respond(404, ['success' => false, 'message' => 'Edition not found.'])
                    : $respond(200, ['success' => true, 'edition' => $edition]);
            }

            if ($method === 'PUT') {
                $send($editions->update($id, $readJson(), $user));
            }

            $notFound();
        }

        if ($sub === 'runoff' && $extra === null && $method === 'PUT') {
            $send($editions->saveRunoff($id, $readJson(), $user));
        }

        if ($sub === 'activate' && $extra === null && $method === 'POST') {
            $send($editions->activate($id, $user));
        }

        if ($sub === 'windows' && in_array($extra, ['nominations', 'voting'], true) && $method === 'PUT') {
            $send(PhaseService::make()->saveWindow($id, $extra, $readJson(), $user));
        }

        if ($sub === 'hero' && $extra === null) {
            if ($method === 'POST') {
                // An upload bigger than post_max_size makes PHP discard the whole body.
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $respond(413, ['success' => false, 'message' => 'The upload is too large.']);
                }

                $send($editions->setHeroImage($id, $_FILES, $user));
            }

            if ($method === 'DELETE') {
                $send($editions->removeHeroImage($id, $user));
            }
        }

        if ($sub === 'categories') {
            $categories = CategoryService::make();

            if ($extra === null && $method === 'GET') {
                $send($categories->list($id));
            }

            if ($extra === null && $method === 'POST') {
                // An upload bigger than post_max_size makes PHP discard the whole body.
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $respond(413, ['success' => false, 'message' => 'The upload is too large.']);
                }

                $send($categories->create($id, $readPayload(), $_FILES, $user));
            }

            if ($extra === 'order' && $method === 'PUT') {
                $body = $readJson();
                $send($categories->reorder($id, $body['ids'] ?? [], $user));
            }
        }

        if ($sub === 'eligibility') {
            $catalogue = CatalogueService::make();

            if ($extra === null && $method === 'PUT') {
                $body = $readJson();
                $send($catalogue->setEligibilityBulk($id, $body['ids'] ?? [], $body['eligible'] ?? null, $user));
            }

            if ($extra !== null && ctype_digit($extra) && $method === 'PUT') {
                $send($catalogue->setEligibility($id, (int) $extra, $readJson(), $user));
            }
        }

        if ($sub === 'shortlist') {
            $shortlist = ShortlistService::make();

            if ($extra === null && $method === 'GET') {
                $send($shortlist->list($id));
            }

            if ($extra === 'publish' && $method === 'POST') {
                $send($shortlist->publish($id, $user));
            }

            if ($extra === 'unpublish' && $method === 'POST') {
                $send($shortlist->unpublish($id, $user));
            }
        }

        if ($sub === 'checklist' && $extra === null && $method === 'GET') {
            $send(PhaseService::make()->checklist($id, 'start_nominations'));
        }

        if ($sub === 'start-nominations' && $extra === null && $method === 'POST') {
            $send(PhaseService::make()->startNominations($id, $user));
        }

        if ($sub === 'picks') {
            $picks = CommunityPickService::make();

            if ($extra === null && $method === 'GET') {
                $send($picks->list($id));
            }

            if ($extra === null && $method === 'POST') {
                $send($picks->add($id, $readJson(), $user));
            }

            if ($extra === 'order' && $method === 'PUT') {
                $body = $readJson();
                $send($picks->reorder($id, $body['ids'] ?? [], $user));
            }

            if ($extra === 'available' && $method === 'GET') {
                $send($picks->available($id, [
                    'q' => is_string($_GET['q'] ?? null) ? $_GET['q'] : '',
                    'entry_type' => is_string($_GET['entry_type'] ?? null) ? $_GET['entry_type'] : '',
                    'offset' => (int) ($_GET['offset'] ?? 0),
                    'limit' => (int) ($_GET['limit'] ?? 25),
                ]));
            }
        }
        
        $review = NominationReviewService::make();

        if ($sub === 'review' && $extra === null && $method === 'GET') {
            $send($review->review($id));
        }

        if ($sub === 'voting-checklist' && $extra === null && $method === 'GET') {
            $send($review->votingChecklist($id));
        }

        if ($sub === 'rankings' && $extra === null && $method === 'POST') {
            $send($review->generateSnapshot($id, $user));
        }

        if ($sub === 'nominations' && $extra === 'close' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.nominations.close', 'anaa.window.closed_early', $id,
                static fn () => $review->prepareCloseEarly($id, $user, $body),
                static fn ($context) => $review->commitCloseEarly($context, $user),
                static fn () => $review->review($id));
        }

        if ($sub === 'nominees' && $extra === 'confirm' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.nominees.confirm', 'anaa.nominees.confirmed', $id,
                static fn () => $review->prepareConfirm($id, $user, $body),
                static fn ($context) => $review->commitConfirm($context, $user),
                static fn () => $review->review($id));
        }

        if ($sub === 'start-voting' && $extra === null && $method === 'POST') {
            $send($review->startVoting($id, $user));
        }

        $voting = VotingService::make();
        $results = ResultsService::make();
        $runoffs = RunoffService::make();
        $reload = static fn () => []; // the page reloads its own data after a protected action

        if ($sub === 'voting' && $extra === null && $method === 'GET') {
            $send($voting->overview($id) + ['can_calculate' => (string) ($user['role'] ?? '') === 'admin']);
        }

        if ($sub === 'voting' && $extra === 'close' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.voting.close', 'anaa.voting.closed_early', $id,
                static fn () => $voting->prepareCloseEarly($id, $user, $body),
                static fn ($context) => $voting->commitCloseEarly($context, $user),
                $reload);
        }

        if ($sub === 'results' && $extra === null && $method === 'GET') {
            $send($results->view($id));
        }

        if ($sub === 'results' && $extra === 'calculate' && $method === 'POST') {
            $send($results->calculate($id, $user));
        }

        if ($sub === 'results' && $extra === 'calculate-after-runoffs' && $method === 'POST') {
            $send($results->calculateAfterRunoffs($id, $user));
        }

        if ($sub === 'runoffs' && $extra === null && $method === 'GET') {
            $send($runoffs->view($id));
        }

        if ($sub === 'runoffs' && $extra === 'start' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.runoffs.start', 'anaa.runoffs.started', $id,
                static fn () => $runoffs->prepareStart($id, $user, $body),
                static fn ($context) => $runoffs->commitStart($context, $user),
                $reload);
        }

        if ($sub === 'runoffs' && $extra === 'close' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.runoffs.close', 'anaa.runoff.closed_early', $id,
                static fn () => $runoffs->prepareCloseEarly($id, $user, $body),
                static fn ($context) => $runoffs->commitCloseEarly($context, $user),
                $reload);
        }

        if ($sub === 'runoffs' && $extra === 'close-all' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.runoffs.close', 'anaa.runoffs.closed_early_all', $id,
                static fn () => $runoffs->prepareCloseAllEarly($id, $user, $body),
                static fn ($context) => $runoffs->commitCloseAllEarly($context, $user),
                $reload);
        }
        
        $winners = WinnersService::make();

        if ($sub === 'readiness' && $extra === null && $method === 'GET') {
            $send($winners->readiness($id) + ['can_void' => (string) ($user['role'] ?? '') === 'admin']);
        }

        if ($sub === 'winners' && $extra === null && $method === 'GET') {
            $send($winners->winners($id));
        }

        if ($sub === 'runoffs' && $extra === 'review' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.runoffs.review', 'anaa.runoff.reviewed', $id,
                static fn () => $runoffs->prepareReview($id, $user, $body),
                static fn ($context) => $runoffs->commitReview($context, $user),
                $reload);
        }

        if ($sub === 'fallback' && $extra === null && $method === 'POST') {
            $send($winners->recordFallback($id, $user, $readJson()));
        }

        if ($sub === 'fallback' && $extra === 'confirm' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.fallback.confirm', 'anaa.fallback.confirmed', $id,
                static fn () => $winners->prepareConfirmFallback($id, $user, $body),
                static fn ($context) => $winners->commitConfirmFallback($context, $user),
                $reload);
        }

        if ($sub === 'results' && $extra === 'confirm' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.results.confirm', 'anaa.results.confirmed', $id,
                static fn () => $winners->prepareConfirmResults($id, $user, $body),
                static fn ($context) => $winners->commitConfirmResults($context, $user),
                $reload);
        }

        if ($sub === 'winners' && $extra === 'publish' && $method === 'POST') {
            $body = $readJson();
            $protect('anaa.winners.publish', 'anaa.winners.published', $id,
                static fn () => $winners->preparePublish($id, $user, $body),
                static fn ($context) => $winners->commitPublish($context, $user),
                $reload);
        }

        if ($sub === 'archive' && $extra === null) {
            $archive = ArchiveService::make();

            if ($method === 'GET') {
                $send($archive->readiness($id, $user));
            }

            if ($method === 'POST') {
                $protect('anaa.edition.archive', 'anaa.edition.archived', $id,
                    static fn () => $archive->prepare($id, $user),
                    static fn ($context) => $archive->commit($context, $user),
                    $reload,
                    static fn () => $archive->settle($id));
            }
        }

        $notFound();
    }

    // ---- /picks/{id} --------------------------------------------------------------------------
    if (($segments[0] ?? null) === 'picks') {
        $pickId = $segments[1] ?? null;

        if ($pickId === null || !ctype_digit($pickId) || count($segments) > 2) {
            $notFound();
        }

        $picks = CommunityPickService::make();

        if ($method === 'PUT') {
            $send($picks->update((int) $pickId, $readJson(), $user));
        }

        if ($method === 'DELETE') {
            $send($picks->remove((int) $pickId, $user));
        }

        $notFound();
    }

    // ---- /categories/{id} ---------------------------------------------------------------------
    if (($segments[0] ?? null) === 'categories') {
        $categoryId = $segments[1] ?? null;
        $action = $segments[2] ?? null;

        if ($categoryId === null || !ctype_digit($categoryId) || count($segments) > 3) {
            $notFound();
        }

        $categoryId = (int) $categoryId;
        $categories = CategoryService::make();

        if ($action === null) {
            if ($method === 'POST') {
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $respond(413, ['success' => false, 'message' => 'The upload is too large.']);
                }

                $send($categories->update($categoryId, $readPayload(), $_FILES, $user));
            }

            if ($method === 'DELETE') {
                $send($categories->delete($categoryId, $user));
            }
        }

        if ($action === 'picker' && $method === 'GET') {
            $send(ShortlistService::make()->picker($categoryId, [
                'q' => is_string($_GET['q'] ?? null) ? $_GET['q'] : '',
                'offset' => (int) ($_GET['offset'] ?? 0),
                'limit' => (int) ($_GET['limit'] ?? 25),
            ]));
        }

        if ($action === 'shortlist') {
            $body = $readJson();

            if ($method === 'POST') {
                $send(ShortlistService::make()->add($categoryId, $body['entry_ids'] ?? [], $user));
            }

            if ($method === 'DELETE') {
                $send(ShortlistService::make()->remove($categoryId, $body['entry_ids'] ?? [], $user));
            }
        }

        $notFound();
    }

    // ---- /catalogue ---------------------------------------------------------------------------
    if (($segments[0] ?? null) === 'catalogue') {
        $entryId = $segments[1] ?? null;
        $action = $segments[2] ?? null;

        if (count($segments) > 3 || ($entryId !== null && !ctype_digit($entryId))) {
            $notFound();
        }

        $catalogue = CatalogueService::make();
        $editionParam = ctype_digit((string) ($_GET['edition'] ?? '')) ? (int) $_GET['edition'] : null;

        if ($entryId === null) {
            if ($method === 'GET') {
                $parentParam = (string) ($_GET['parent_id'] ?? '');

                // Types are fixed here (a real boolean and real integers) so nothing depends on string handling.
                $send($catalogue->search([
                    'q' => is_string($_GET['q'] ?? null) ? $_GET['q'] : '',
                    'entry_type' => is_string($_GET['entry_type'] ?? null) ? $_GET['entry_type'] : '',
                    'status' => is_string($_GET['status'] ?? null) ? $_GET['status'] : '',
                    'parent_id' => ctype_digit($parentParam) ? (int) $parentParam : '',
                    'include_archived' => ($_GET['include_archived'] ?? '') === '1',
                    'offset' => (int) ($_GET['offset'] ?? 0),
                    'limit' => (int) ($_GET['limit'] ?? 25),
                ], $editionParam));
            }

            if ($method === 'POST') {
                if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                    $respond(413, ['success' => false, 'message' => 'The upload is too large.']);
                }

                $send($catalogue->create($readPayload(), $_FILES, $user));
            }

            $notFound();
        }

        $entryId = (int) $entryId;

        if ($action === null && $method === 'GET') {
            $send($catalogue->get($entryId, $editionParam));
        }

        if ($action === null && $method === 'POST') {
            if (empty($_POST) && empty($_FILES) && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
                $respond(413, ['success' => false, 'message' => 'The upload is too large.']);
            }

            $send($catalogue->update($entryId, $readPayload(), $_FILES, $user));
        }

        if ($action === 'archived' && $method === 'PUT') {
            $body = $readJson();

            if (!is_bool($body['archived'] ?? null)) {
                $respond(422, ['success' => false, 'message' => 'Choose archived or restored.']);
            }

            $send($catalogue->setArchived($entryId, $body['archived'], $user));
        }

        $notFound();
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}