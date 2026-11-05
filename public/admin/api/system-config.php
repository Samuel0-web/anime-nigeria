<?php
declare(strict_types=1);

use App\Core\Logger;
use App\Database\Database;
use App\Services\ProtectedChangeService;
use App\Services\RateLimiter;
use App\Services\SystemConfigService;

/**
 * Admin-only system configuration. Every change goes through ProtectedChangeService, which
 * requires a step-up grant (header X-Step-Up-Token) for the exact scope.
 *
 * - GET    /admin/api/system-config                       Overview (never secrets)
 * - GET    /admin/api/system-config/smtp                  SMTP view
 * - PUT    /admin/api/system-config/smtp                  [smtp.update]
 * - DELETE /admin/api/system-config/smtp                  [smtp.reset]
 * - POST   /admin/api/system-config/smtp/test             Test email to the signed-in admin (saves nothing)
 * - GET    /admin/api/system-config/google-oauth          Google sign-in view
 * - PUT    /admin/api/system-config/google-oauth          [google_oauth.update]  { client_id, client_secret }
 * - DELETE /admin/api/system-config/google-oauth          [google_oauth.reset]
 * - POST   /admin/api/system-config/google-oauth/test     Ask Google to check the credentials (saves nothing)
 * - GET    /admin/api/system-config/maintenance           Maintenance view
 * - PUT    /admin/api/system-config/maintenance           [maintenance.update]  { enabled, message }
 *
 * The router has already verified CSRF for non-GET methods.
 */
header('Content-Type: application/json');

$respond = static function (int $status, array $payload): never {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
};

// Enforced here on the server. Hiding the section in the UI is not the boundary.
$user = $auth->guest() ? null : $auth->user();
$session = $user === null ? null : $auth->currentLoginSession();

if ($user === null || $session === null) {
    $respond(401, ['success' => false, 'message' => 'Unauthorized.']);
}

if (($user['role'] ?? '') !== 'admin') {
    $respond(403, ['success' => false, 'message' => 'Only administrators can manage system configuration.']);
}

$adminId = (int) $user['id'];
$sessionId = (int) $session['id'];
$method = $_SERVER['REQUEST_METHOD'];
$segments = $apiPath ?? [];
$token = isset($_SERVER['HTTP_X_STEP_UP_TOKEN']) && is_string($_SERVER['HTTP_X_STEP_UP_TOKEN'])
    ? trim($_SERVER['HTTP_X_STEP_UP_TOKEN']) : null;

$notFound = static fn (): never => $respond(404, ['success' => false, 'message' => 'API endpoint not found.']);
$notAllowed = static function (array $allowed) use ($respond): never {
    header('Allow: ' . implode(', ', $allowed));
    $respond(405, ['success' => false, 'message' => 'Method not allowed.']);
};
$readJson = static function (): array {
    $raw = file_get_contents('php://input');
    $decoded = ($raw === false || trim($raw) === '') ? [] : json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
};

// Maps a ProtectedChangeService result to the response. $view builds the fresh view after a success.
$finish = static function (array $result, callable $view) use ($respond): never {
    if ($result['success']) {
        $respond(200, ['success' => true, 'notification' => $result['notification'], 'data' => $view()]);
    }

    $payload = ['success' => false];

    foreach (['code', 'message', 'errors'] as $key) {
        if (isset($result[$key])) {
            $payload[$key] = $result[$key];
        }
    }

    $respond((int) $result['status'], $payload);
};

// Test endpoints make outbound connections, so they are rate limited server-side.
$throttleTest = static function () use ($respond, $adminId): void {
    $limiter = new RateLimiter(Database::connection(), $adminId);

    if ($limiter->tooManyAttempts('config_test')) {
        $respond(429, ['success' => false, 'retry_after' => $limiter->remainingSeconds('config_test'),
            'message' => 'Too many tests. Please wait a few minutes.']);
    }

    $limiter->hit('config_test');
};

try {
    $service = SystemConfigService::make();
    $protected = ProtectedChangeService::make();
    $area = $segments[0] ?? null;
    $sub = $segments[1] ?? null;

    if ($segments === []) {
        $method === 'GET' ?: $notAllowed(['GET']);
        $respond(200, ['success' => true, 'data' => [
            'smtp' => $service->smtpView(),
            'google_oauth' => $service->googleOAuthView(),
            'maintenance' => $service->maintenanceView(),
        ]]);
    }

    // ---- SMTP ---------------------------------------------------------------------
    if ($area === 'smtp' && count($segments) <= 2) {
        if ($sub === null) {
            if ($method === 'GET') {
                $respond(200, ['success' => true, 'data' => ['smtp' => $service->smtpView()]]);
            }

            if ($method === 'PUT') {
                $body = $readJson();
                session_write_close(); // the connection check can take a while

                $finish($protected->execute($user, $sessionId, 'smtp.update', $token,
                    'system_config.smtp.updated', 'system_config', 'smtp',
                    static fn () => $service->prepareSmtpUpdate($body),
                    static fn ($context) => $service->commitSmtpUpdate($context, $adminId)
                ), static fn () => ['smtp' => $service->smtpView()]);
            }

            if ($method === 'DELETE') {
                $finish($protected->execute($user, $sessionId, 'smtp.reset', $token,
                    'system_config.smtp.reset', 'system_config', 'smtp',
                    static fn () => $service->prepareSmtpReset(),
                    static fn () => $service->commitSmtpReset()
                ), static fn () => ['smtp' => $service->smtpView()]);
            }

            $notAllowed(['GET', 'PUT', 'DELETE']);
        }

        if ($sub === 'test') {
            $method === 'POST' ?: $notAllowed(['POST']);
            $throttleTest();
            $body = $readJson();
            session_write_close();
            $result = $service->testSmtp((string) $user['email'], $body);

            if (!$result['success']) {
                $respond(422, ['success' => false, 'errors' => $result['errors']]);
            }

            $respond(200, ['success' => true, 'message' => 'Test email sent to ' . $user['email'] . '. Check your inbox.']);
        }
    }

    // ---- Google sign-in -----------------------------------------------------------
    if ($area === 'google-oauth' && count($segments) <= 2) {
        if ($sub === null) {
            if ($method === 'GET') {
                $respond(200, ['success' => true, 'data' => ['google_oauth' => $service->googleOAuthView()]]);
            }

            if ($method === 'PUT') {
                $body = $readJson();
                session_write_close(); // asking Google can take a while

                $finish($protected->execute($user, $sessionId, 'google_oauth.update', $token,
                    'system_config.google_oauth.updated', 'system_config', 'google_oauth',
                    static fn () => $service->prepareGoogleUpdate($body),
                    static fn ($context) => $service->commitGoogleUpdate($context, $adminId)
                ), static fn () => ['google_oauth' => $service->googleOAuthView()]);
            }

            if ($method === 'DELETE') {
                $finish($protected->execute($user, $sessionId, 'google_oauth.reset', $token,
                    'system_config.google_oauth.reset', 'system_config', 'google_oauth',
                    static fn () => $service->prepareGoogleReset(),
                    static fn () => $service->commitGoogleReset()
                ), static fn () => ['google_oauth' => $service->googleOAuthView()]);
            }

            $notAllowed(['GET', 'PUT', 'DELETE']);
        }

        if ($sub === 'test') {
            $method === 'POST' ?: $notAllowed(['POST']);
            $throttleTest();
            $body = $readJson();
            session_write_close();
            $result = $service->testGoogle($body);

            if (!$result['success']) {
                $respond(422, ['success' => false, 'errors' => $result['errors']]);
            }

            if ($result['result'] === 'redirect_mismatch') {
                $respond(200, ['success' => true, 'warning' =>
                    'Google accepted the credentials but doesn’t recognise the redirect URI. Add it under “Authorised redirect URIs” for this client.']);
            }

            $respond(200, ['success' => true, 'message' =>
                'Google accepted the client ID and secret. Only a real sign-in can confirm the redirect URI.']);
        }
    }

    // ---- Maintenance --------------------------------------------------------------
    if ($area === 'maintenance' && count($segments) === 1) {
        if ($method === 'GET') {
            $respond(200, ['success' => true, 'data' => ['maintenance' => $service->maintenanceView()]]);
        }

        if ($method === 'PUT') {
            $body = $readJson();

            $finish($protected->execute($user, $sessionId, 'maintenance.update', $token,
                'system_config.maintenance.updated', 'system_config', 'maintenance',
                static fn () => $service->prepareMaintenanceUpdate($body),
                static fn ($context) => $service->commitMaintenanceUpdate($context, $adminId)
            ), static fn () => ['maintenance' => $service->maintenanceView()]);
        }

        $notAllowed(['GET', 'PUT']);
    }

    $notFound();
} catch (\Throwable $e) {
    Logger::error($e);
    $respond(500, ['success' => false, 'message' => 'Something went wrong. Please try again.']);
}