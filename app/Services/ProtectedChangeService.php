<?php
namespace App\Services;

use App\Core\Config;
use App\Core\Logger;
use App\Database\Database;
use App\Mail\Mail;
use App\Mail\SmtpMailer;
use App\Models\User;
use PDO;

/**
 * The single path for a protected configuration change. It enforces, in order:
 *   1. the scope exists and the actor's role may use it;
 *   2. a valid grant for exactly this user, session and scope is presented (claim);
 *   3. prepare():  validation and slow checks, NO writes (a failure leaves the grant for a retry,
 *                  but every presentation is counted, so it cannot be retried indefinitely);
 *   4. one transaction: consume the grant (atomic, single use) -> commit() -> audit row;
 *      any failure rolls the lot back, including a failed audit write;
 *   5. after commit: security notice to the acting administrator's verified email, whose failure
 *      is audited and reported but never undoes the change.
 *
 * Callbacks:
 *   $prepare(): array{errors?: array<string,string>, reason?: string, context?: mixed}
 *   $commit(mixed $context): array{summary: list<string>, metadata: array<string,mixed>}
 *
 * Returns array{success, status, ...}; on success also 'notification' = sent|failed|unavailable.
 */
final class ProtectedChangeService {
    public function __construct(private StepUpService $stepUp, private PDO $db, private Mail $mail) {}

    public static function make(): self {
        $db = Database::connection();

        return new self(StepUpService::make(), $db, new Mail(new SmtpMailer(), (string) Config::get('APP_URL')));
    }

    public function execute(array $actor, int $sessionId, string $scope, ?string $token, string $action,
        string $resourceType, string $resourceId, callable $prepare, callable $commit
    ): array {
        $snapshot = AuditService::actorFrom($actor);
        $scopeConfig = $this->stepUp->scope($scope, $actor);

        if ($scopeConfig === null) {
            AuditService::recordThrottled('step_up.grant_rejected', 'step_up', $scope, 'denied',
                ['scope' => $scope, 'reason' => 'forbidden'], $snapshot);

            return ['success' => false, 'status' => 403, 'code' => 'forbidden',
                'message' => 'You do not have permission to make this change.'];
        }

        $grantId = $this->stepUp->claim((int) $actor['id'], $sessionId, $scope, $token);

        if ($grantId === null) {
            AuditService::recordThrottled('step_up.grant_rejected', 'step_up', $scope, 'denied',
                ['scope' => $scope, 'reason' => $token === null ? 'missing' : 'invalid'], $snapshot);

            return ['success' => false, 'status' => 403, 'code' => 'step_up_required',
                'message' => 'Verification expired or is missing. Please verify again.'];
        }

        try {
            $prepared = $prepare();
        } catch (\Throwable $e) {
            Logger::error($e);
            AuditService::record($action, $resourceType, $resourceId, 'failure', ['reason' => 'error'], $snapshot);

            return ['success' => false, 'status' => 500, 'message' => 'Something went wrong. Nothing was changed.'];
        }

        if (!empty($prepared['errors'])) {
            AuditService::record($action, $resourceType, $resourceId, 'failure',
                ['reason' => $prepared['reason'] ?? 'validation'], $snapshot);

            return ['success' => false, 'status' => 422, 'errors' => $prepared['errors']];
        }

        $this->db->beginTransaction();

        try {
            if (!$this->stepUp->consume($grantId)) {
                $this->db->rollBack();
                AuditService::record('step_up.grant_rejected', 'step_up', $scope, 'denied',
                    ['scope' => $scope, 'reason' => 'replayed'], $snapshot);

                return ['success' => false, 'status' => 403, 'code' => 'step_up_required',
                    'message' => 'This verification was already used. Please verify again.'];
            }

            $result = $commit($prepared['context'] ?? null);
            AuditService::record($action, $resourceType, $resourceId, 'success', $result['metadata'] ?? [], $snapshot);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }

            Logger::error($e);
            AuditService::record($action, $resourceType, $resourceId, 'failure', ['reason' => 'error'], $snapshot);

            return ['success' => false, 'status' => 500, 'message' => 'The change could not be saved. Nothing was changed.'];
        }

        return ['success' => true, 'status' => 200,
            'notification' => $this->notify($actor, $scopeConfig, $scope, $resourceId, $result['summary'] ?? [])];
    }

    private function notify(array $actor, array $scopeConfig, string $scope, string $resourceId, array $summary): string {
        $snapshot = AuditService::actorFrom($actor);
        $award = ($scopeConfig['notice'] ?? '') === 'award';
        $noticeAction = $award ? 'anaa.change_notified' : 'system_config.change_notified';
        $noticeResource = $award ? 'anaa_edition' : 'system_config';

        try {
            $fresh = (new User($this->db))->findById((int) $actor['id']);
            $email = $fresh === false ? '' : (string) $fresh['email'];

            if ($fresh === false || empty($fresh['email_verified_at']) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                AuditService::record($noticeAction, $noticeResource, $resourceId, 'failure',
                    ['scope' => $scope, 'reason' => 'no_verified_email'], $snapshot);

                return 'unavailable';
            }

            $timezone = PreferencesService::make()->timezone((int) $actor['id']);
            $when = (new \DateTimeImmutable('now', new \DateTimeZone($timezone)))->format('j M Y, H:i') . " ({$timezone})";
            $sent = $award
                ? $this->mail->sendAwardActionNotice($email, (string) $fresh['fullname'],
                    (string) ($scopeConfig['did'] ?? $scopeConfig['label']), $summary, $when, $snapshot['label'])
                : $this->mail->sendConfigChangeNotice($email, (string) $fresh['fullname'],
                    $scopeConfig['area'], $summary, $when, $snapshot['label']);

            AuditService::record($noticeAction, $noticeResource, $resourceId,
                $sent ? 'success' : 'failure', ['scope' => $scope, 'reason' => $sent ? null : 'delivery'], $snapshot);

            return $sent ? 'sent' : 'failed';
        } catch (\Throwable $e) {
            Logger::error($e);

            return 'failed';
        }
    }
}