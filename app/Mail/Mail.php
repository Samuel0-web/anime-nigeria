<?php
namespace App\Mail;

use App\Core\Logger;
use App\Database\Database;
use App\Mail\Templates\VerifyEmail;
use App\Mail\Templates\PasswordReset;
use App\Mail\Templates\StepUpCode;
use App\Mail\Templates\ConfigChanged;
use App\Mail\Templates\AwardActionNotice;
use App\Models\UserPreference;

class Mail {
    private ?UserPreference $preferences = null;

    public function __construct(private readonly Mailer $mailer, private readonly string $appUrl,) {}

    // ------------------------------------------------------------------
    // MANDATORY account and security emails. They call the mailer directly
    // and are never affected by user preferences. Keep it that way.
    // ------------------------------------------------------------------
    public function sendVerificationEmail(string $email, string $name, string $token ): bool {
        $url = rtrim($this->appUrl, '/') . '/auth/verify?token=' . urlencode($token);

        return $this->mailer->send($email, 'Confirm your email to activate your account',
            VerifyEmail::render($name, $url)
        );
    }

    public function sendPasswordResetEmail(string $email, string $name, string $token): bool {
        $url = rtrim($this->appUrl, '/') . '/auth/reset-password?token=' . urlencode($token);

        return $this->mailer->send(
            $email,
            'Reset your Anime Nigeria password',
            PasswordReset::render($name, $url)
        );
    }

    // Mandatory security emails: they use the mailer directly and are never affected by
    // optional-email preferences. Both return false on any failure and never throw.
    public function sendStepUpCode(string $email, string $name, string $code, string $purposeVerb, int $minutes): bool {
        try {
            return $this->mailer->send($email, 'Your Anime Nigeria verification code',
                StepUpCode::render($name, $code, $purposeVerb, $minutes));
        } catch (\Throwable $e) {
            Logger::error($e);
            return false;
        }
    }

    /** @param list<string> $summary Descriptions of what changed. Never values or secrets. */
    public function sendConfigChangeNotice(string $email, string $name, string $area, array $summary,
        string $when, string $actorLabel
    ): bool {
        try {
            return $this->mailer->send($email, 'Security notice: a system setting was changed',
                ConfigChanged::render($name, $area, $summary, $when, $actorLabel));
        } catch (\Throwable $e) {
            Logger::error($e);
            return false;
        }
    }

    /**
     * Mandatory security notice for an Anime Awards administrative action. Distinct from the
     * configuration notice: nothing about system settings changed. Returns false on any failure.
     *
     * @param list<string> $summary Counts and outcomes only, never user-entered text.
     */
    public function sendAwardActionNotice(string $email, string $name, string $did, array $summary,
        string $when, string $actorLabel
    ): bool {
        try {
            return $this->mailer->send($email, 'Security notice: an Anime Awards action was confirmed with your account',
                AwardActionNotice::render($name, $did, $summary, $when, $actorLabel));
        } catch (\Throwable $e) {
            Logger::error($e);
            return false;
        }
    }

    // ------------------------------------------------------------------
    // OPTIONAL emails. Every optional email MUST be sent through here.
    // Returns false when it was skipped (opted out, or the preference could
    // not be read) or the mailer reported a failure. When in doubt it does not send.
    // ------------------------------------------------------------------
    public function sendOptional(int $userId, string $email, string $subject, string $html,
        ?string $text = null
    ): bool {
        try {
            $this->preferences ??= new UserPreference(Database::connection());

            if (!$this->preferences->allows($userId, 'optional_emails_enabled')) {
                return false;
            }
        } catch (\Throwable $e) {
            Logger::error($e);
            return false;
        }

        return $this->mailer->send($email, $subject, $html, $text);
    }
}