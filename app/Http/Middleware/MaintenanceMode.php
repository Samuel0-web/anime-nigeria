<?php
namespace App\Http\Middleware;

use App\Auth\Auth;
use App\Core\Logger;
use App\Security\Csrf;
use App\Services\SystemConfigService;

/**
 * Member-area maintenance guard. Called ONLY from public/router.php, at the three places a
 * member request enters: member pages, member APIs, member streams. No page repeats this check.
 *
 * Never blocked (they never call this): public pages, sign up, login, logout, /admin/*, and
 * the component and asset routes. Administrators and moderators pass through.
 * Everyone else gets 503 + Retry-After; pages see a standalone page, APIs get JSON.
 */
final class MaintenanceMode {
    private const RETRY_AFTER = 300;

    /** @param 'page'|'api'|'stream' $kind */
    public static function enforce(Auth $auth, string $kind): void {
        try {
            $state = SystemConfigService::make()->maintenanceState();
        } catch (\Throwable $e) {
            Logger::error($e);

            return; // an unreadable setting must not lock everyone out
        }

        if (!$state['enabled']) {
            return;
        }

        $signedIn = false;

        try {
            if ($auth->check()) {
                $signedIn = true;

                if (in_array((string) ($auth->user()['role'] ?? ''), ['admin', 'moderator'], true)) {
                    return;
                }
            }
        } catch (\Throwable $e) {
            Logger::error($e);
        }

        http_response_code(503);
        header('Retry-After: ' . self::RETRY_AFTER);
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex');

        if ($kind === 'api') {
            header('Content-Type: application/json');
            echo json_encode(['success' => false, 'maintenance' => true, 'message' => $state['message']],
                JSON_UNESCAPED_SLASHES);
            exit;
        }

        if ($kind === 'stream') {
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Service unavailable';
            exit;
        }

        $maintenanceMessage = $state['message'];
        $maintenanceSignedIn = $signedIn;
        $maintenanceToken = $signedIn ? Csrf::token() : '';
        require ROOT_PATH . '/includes/maintenance.php';
        exit;
    }
}