<?php
// public/member/api/awards.php
// Member endpoints for the Anime Awards:
//   GET|POST /member/api/awards/nominations   status, submit {category, nominee}
//   GET|POST /member/api/awards/votes         status, submit {votes: {slug: nomineeId}}
//   GET|POST /member/api/awards/runoffs       status, submit {votes: {slug: nomineeId}}
// Every rule (who may take part, the open window, one per category per UTC day) is enforced in the services and
// the database. Status responses carry only the member's own choices, never any counts.

use App\Core\Logger;
use App\Services\Awards\NominationService;
use App\Services\Awards\RunoffService;
use App\Services\Awards\VotingService;
use App\Database\Database;
use App\Services\RateLimiter;

header('Content-Type: application/json');
header('Cache-Control: no-store');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$user = $auth->guest() ? null : $auth->user();

if ($user === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

$readJson = static function (): array {
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
};

// Services return Result arrays: success, or a failure with its own HTTP status.
$send = static function (array $result) use ($respond): never {
    if (!empty($result['success'])) {
        $respond(200, $result);
    }

    $respond((int) ($result['status'] ?? 422), $result);
};

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$segments = $apiPath ?? [];
$resource = $segments[0] ?? null;
$notFound = static fn () => $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
$allow = static function (array $methods) use ($method, $respond): void {
    if (!in_array($method, $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
    }
};

// Each POST counts toward the limit. The database already allows one nomination or vote per category per day,
// so normal use is a handful of requests a day.
$throttle = static function () use ($user, $respond): void {
    $limiter = new RateLimiter(Database::connection(), (int) $user['id']);

    if ($limiter->tooManyAttempts('awards_submit')) {
        $respond(429, [
            'success' => false,
            'retry_after' => $limiter->remainingSeconds('awards_submit'),
            'message' => 'You are doing that too often. Please wait a little before trying again.',
        ]);
    }

    $limiter->hit('awards_submit');
};

try {
    if (count($segments) !== 1) {
        $notFound();
    }

    if ($method === 'POST') {
        $throttle();
    }

    if ($resource === 'nominations') {
        $allow(['GET', 'POST']);
        $service = NominationService::make();

        if ($method === 'GET') {
            $send($service->status($user));
        }

        $body = $readJson();
        $send($service->submit($user, $body['category'] ?? null, $body['nominee'] ?? null));
    }

    if ($resource === 'votes') {
        $allow(['GET', 'POST']);
        $service = VotingService::make();

        if ($method === 'GET') {
            $send($service->status($user));
        }

        $body = $readJson();
        $send($service->submit($user, $body['votes'] ?? null));
    }

    if ($resource === 'runoffs') {
        $allow(['GET', 'POST']);
        $service = RunoffService::make();

        if ($method === 'GET') {
            $send($service->status($user));
        }

        $body = $readJson();
        $send($service->submit($user, $body['votes'] ?? null));
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}