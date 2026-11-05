<?php
namespace App\Mail;

use App\Core\Logger;
use App\Services\SystemConfigService;
use PHPMailer\PHPMailer\Exception;
use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

class SmtpMailer implements Mailer {
    public const ERROR_CONNECT = 'Could not connect to the SMTP server. Check the host, port and encryption.';
    public const ERROR_AUTH = 'The SMTP server rejected the username or password.';

    private const TIMEOUT = 15;

    /**
     * @param array|null $config Explicit settings (to verify or test proposed values).
     *                           Null means "the effective configuration", read when a message is sent,
     *                           so an administrator's change applies to the very next email.
     */
    public function __construct(private ?array $config = null) {}

    public function send(string $to, string $subject, #[\SensitiveParameter] string $html, ?string $text = null): bool {
        try {
            $mail = $this->build();
            $mail->addAddress($to);
            $mail->Subject = $subject;
            $mail->Body = $html;
            $mail->AltBody = $text ?? strip_tags($html);

            return $mail->send();
        } catch (Exception $e) {
            // Log a fresh exception: a PHPMailer trace can carry the first characters of the
            // password as a call argument.
            Logger::error(new RuntimeException('SMTP send failed: ' . $e->getMessage()));

            throw new RuntimeException('Unable to send verification email. Please try again.');
        }
    }

    /**
     * Opens a connection and authenticates, without sending anything.
     * @throws RuntimeException with a message that is safe to show an administrator.
     */
    public function verify(): void {
        $mail = null;

        try {
            $mail = $this->build();

            if (!$mail->smtpConnect()) {
                throw new RuntimeException(self::ERROR_CONNECT);
            }
        } catch (Exception $e) {
            Logger::error(new RuntimeException('SMTP verification failed: ' . $e->getMessage()));

            throw new RuntimeException(
                stripos($e->getMessage(), 'authenticate') !== false ? self::ERROR_AUTH : self::ERROR_CONNECT
            );
        } finally {
            $mail?->smtpClose();
        }
    }

    private function build(): PHPMailer {
        $config = $this->config ?? SystemConfigService::make()->smtpEffective();

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string) $config['host'];
        $mail->Port = (int) $config['port'];
        $mail->Timeout = self::TIMEOUT;

        if ((string) $config['username'] !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = (string) $config['username'];
            $mail->Password = (string) $config['password'];
        }

        $mail->SMTPSecure = match ($config['encryption']) {
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            default => false,
        };

        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $mail->setFrom((string) $config['from_address'], (string) $config['from_name']);
        $mail->isHTML(true);

        return $mail;
    }
}