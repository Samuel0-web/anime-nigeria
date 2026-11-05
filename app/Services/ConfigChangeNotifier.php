<?php
namespace App\Services;

use App\Core\Logger;
use App\Mail\Mail;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Security notice emailed to the administrator who made a protected change. Reusable by any
 * future protected area. Call it only AFTER the change has committed.
 *
 * It never throws and never rolls anything back: a delivery failure is logged, audited, and
 * reported to the caller as 'failed' so the UI can say "saved, but the notice could not be sent".
 * Only the TYPES of settings changed are included, never values or secrets.
 */
final class ConfigChangeNotifier {
    /** @param string[] $changeTypes @return 'sent'|'failed' */
    public static function notify(array $actor, string $resourceId, string $area, array $changeTypes): string {
        $reason = null;

        try {
            if (empty($actor['email_verified_at']) || !filter_var((string) ($actor['email'] ?? ''), FILTER_VALIDATE_EMAIL)) {
                $reason = 'unverified_email';
            } else {
                $zone = PreferencesService::make()->timezone((int) $actor['id']);
                $when = (new DateTimeImmutable('now', new DateTimeZone($zone)))->format('j M Y, H:i T');
                $label = (string) $actor['fullname'] . ((string) ($actor['username'] ?? '') !== '' ? ' (@' . $actor['username'] . ')' : '');
                $sent = Mail::make()->sendConfigChangeNotice((string) $actor['email'], (string) $actor['fullname'],
                    $area, $changeTypes, $when, $label);

                if (!$sent) {
                    $reason = 'delivery_failed';
                }
            }
        } catch (\Throwable) {
            Logger::error(new \RuntimeException('Configuration change notification could not be delivered.'));
            $reason = 'delivery_failed';
        }

        AuditLogger::record('system_config.change_notification', $reason === null ? 'success' : 'failure',
            'system_config', $resourceId, ['area' => $area] + ($reason !== null ? ['reason' => $reason] : []), $actor);

        return $reason === null ? 'sent' : 'failed';
    }
}