<?php
declare(strict_types=1);

use App\Core\Logger;
use App\Services\AuditService;
use App\Services\StepUpService;

/**
 * Step-up verification. Scope rules (including which roles may use a scope) live in
 * config/step_up_scopes.php, so this endpoint is generic.
 *
 * - GET  /admin/api/step-up?scope=...   Which method applies + any active code challenge
 * - POST /admin/api/step-up/challenge   Email a code (email-code accounts only)
 * - POST /admin/api/step-up/verify      { scope, code | password }  ->  { token }
 */
header('Content-Type: application/json');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

$user = $auth->guest() ? null : $auth->user();
$session = $user === null ? null : $auth->currentLoginSession();

if ($user === null || $session === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

$sessionId = (int) $session['id'];
$actor = AuditService::actorFrom($user);
$method = $_SERVER['REQUEST_METHOD'];
$segments = $apiPath ?? [];
$body = [];

if ($method !== 'GET') {
    $raw = file_get_contents('php://input');
    $decoded = ($raw === false || trim($raw) === '') ? [] : json_decode($raw, true);
    $body = is_array($decoded) ? $decoded : [];
}

$scope = is_string($body['scope'] ?? null) ? $body['scope'] : (is_string($_GET['scope'] ?? null) ? $_GET['scope'] : '');

$unavailable = [
    'no_verified_email' => 'Your account has no verified email address, so verification is not possible. Ask someone with server access to use the recovery tool.',
    'not_configured' => 'Verification codes can’t be sent because the server is missing a valid APP_KEY.',
    'not_needed' => 'This account verifies with its password.',
    'unavailable' => 'Verification isn’t available for this account.',
];

$limited = static function (array $result) use ($respond, $actor, $scope): never {
    AuditService::recordThrottled('step_up.rate_limited', 'step_up', $scope, 'denied',
        ['scope' => $scope, 'limit' => $result['limit'] ?? 'verify'], $actor);

    $seconds = (int) ($result['retry_after'] ?? 60);
    $respond(429, ['success' => false, 'retry_after' => $seconds,
        'message' => 'Too many attempts. Please try again in ' . max(1, (int) ceil($seconds / 60)) . ' minute(s).']);
};

try {
    $service = StepUpService::make();

    // ---- GET /step-up?scope= ------------------------------------------------------
    if ($segments === [] && $method === 'GET') {
        $status = $service->statusFor($user, $sessionId, $scope);

        if (!$status['ok']) {
            $respond(403, ['success' => false, 'message' => 'You do not have permission to do this.']);
        }

        unset($status['ok']);
        $respond(200, ['success' => true, 'data' => $status]);
    }

    // ---- POST /step-up/challenge --------------------------------------------------
    if (($segments[0] ?? null) === 'challenge' && count($segments) === 1) {
        if ($method !== 'POST') {
            header('Allow: POST');
            $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
        }

        session_write_close(); // sending the email can take a while: don't hold the session lock
        $result = $service->issue($user, $sessionId, $scope);

        if ($result['ok']) {
            AuditService::record('step_up.challenge_issued', 'step_up', $scope, 'success',
                ['scope' => $scope, 'method' => 'email_code'], $actor);
            unset($result['ok']);
            $respond(200, ['success' => true, 'data' => $result]);
        }

        if ($result['status'] === 429) {
            $limited($result);
        }

        if (($result['reason'] ?? '') === 'delivery') {
            AuditService::record('step_up.challenge_failed', 'step_up', $scope, 'failure',
                ['scope' => $scope, 'reason' => 'delivery'], $actor);
            $respond(502, ['success' => false,
                'message' => 'We couldn’t send the code. Check the email settings or try again shortly.']);
        }

        $respond($result['status'], ['success' => false,
            'errors' => ['general' => $unavailable[$result['reason'] ?? 'unavailable'] ?? $unavailable['unavailable']]]);
    }

    // ---- POST /step-up/verify -----------------------------------------------------
    if (($segments[0] ?? null) === 'verify' && count($segments) === 1) {
        if ($method !== 'POST') {
            header('Allow: POST');
            $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
        }

        $isPassword = isset($body['password']);
        $result = $isPassword
            ? $service->verifyPassword($user, $sessionId, $scope, is_string($body['password']) ? $body['password'] : '')
            : $service->verifyEmailCode($user, $sessionId, $scope, is_string($body['code'] ?? null) ? $body['code'] : '');
        $usedMethod = $isPassword ? 'password' : 'email_code';

        if ($result['ok']) {
            AuditService::record('step_up.verified', 'step_up', $scope, 'success',
                ['scope' => $scope, 'method' => $usedMethod], $actor);
            $respond(200, ['success' => true, 'data' => ['token' => $result['token'], 'expires_in' => $result['expires_in']]]);
        }

        if ($result['status'] === 429) {
            $limited($result);
        }

        if (($result['reason'] ?? '') === 'invalid') {
            AuditService::record('step_up.verification_failed', 'step_up', $scope, 'failure',
                ['scope' => $scope, 'method' => $usedMethod,
                    'attempts_left' => $isPassword ? null : ($result['challenge']['attempts_left'] ?? 0)], $actor);

            $respond(422, ['success' => false, 'challenge' => $result['challenge'] ?? null,
                'errors' => [$isPassword ? 'password' : 'code' =>
                    $isPassword ? 'Incorrect password.' : 'That code is incorrect or has expired.']]);
        }

        $respond($result['status'], ['success' => false,
            'errors' => ['general' => $unavailable[$result['reason'] ?? 'unavailable'] ?? $unavailable['unavailable']]]);
    }

    $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}