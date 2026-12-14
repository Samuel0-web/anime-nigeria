<?php
namespace App\Services;

use App\Core\Config;
use App\Database\Database;
use App\Auth\GoogleClient;
use App\Mail\SmtpMailer;
use App\Models\SystemSetting;
use App\Models\User;
use App\Security\SecretBox;

/**
 * Effective configuration for the settings an administrator may manage (SMTP now; Google OAuth
 * and maintenance mode in later batches).
 *
 * PRECEDENCE
 *   1. A saved override that can be read wins.
 *   2. A saved override that cannot be read (for example APP_KEY changed) is an error, never a
 *      silent fallback. "Reset to defaults" is the recovery.
 *   3. With no override, the MAIL_* environment values apply.
 *
 * Nothing is cached across requests: every request is a fresh PHP process and reads the row when
 * it needs it, so a change applies to the next send and there is no stale copy to invalidate.
 * Secrets never leave this service in any "view" and never appear in an error message.
 */
final class SystemConfigService {
    public const SMTP = 'smtp';
    public const MAINTENANCE = 'maintenance';
    public const GOOGLE = 'google_oauth';
    public const ANAA_MAIL = 'anaa_mail';

    private const GOOGLE_SECRET_CONTEXT = 'system_settings:google_oauth';
    private const DEFAULT_MAINTENANCE_MESSAGE = 'We are making improvements and will be back shortly. Thank you for your patience.';
    private const MAINTENANCE_MESSAGE_MAX = 500;

    private const ENCRYPTIONS = ['tls', 'ssl', 'none'];
    private const SECRET_CONTEXT = 'system_settings:smtp';
    private const PRODUCTION_PORTS = [25, 465, 587, 2525];
    private const DEV_ENVIRONMENTS = ['local', 'development', 'dev', 'testing'];

    private static ?self $instance = null;

    public function __construct(private SystemSetting $settings, private User $users) {}

    public static function make(): self {
        $db = Database::connection();

        return self::$instance ??= new self(new SystemSetting($db), new User($db));
    }

    // =========================================================================
    // Effective configuration (used by SmtpMailer at send time)
    // =========================================================================
    /** @throws \RuntimeException when the configuration is incomplete or an override is unreadable. */
    public function smtpEffective(): array {
        $row = $this->settings->find(self::SMTP);
        $config = $row !== null ? $this->readSmtpOverride($row) : $this->smtpFromEnvironment();

        if (!self::smtpComplete($config)) {
            throw new \RuntimeException('Mail configuration is incomplete.');
        }

        return $config;
    }

    // =========================================================================
    // Safe view for the admin UI (never contains the password)
    // =========================================================================
    public function smtpView(): array {
        $row = $this->settings->find(self::SMTP);

        if ($row === null) {
            $env = $this->smtpFromEnvironment();

            return $this->smtpViewFrom($env, 'environment',
                self::smtpComplete($env) ? 'environment' : 'not_configured', $env['password'] !== ''
            );
        }

        $status = 'configured';

        try {
            $config = $this->readSmtpOverride($row);
        } catch (\Throwable) {
            $status = 'unreadable';
            $stored = json_decode((string) $row['settings'], true);
            $config = is_array($stored) ? $stored : [];
        }

        $updater = $row['updated_by'] !== null ? $this->users->findById((int) $row['updated_by']) : false;

        return $this->smtpViewFrom($config, 'database', $status, $row['secret'] !== null, [
            'verified_at' => $config['verified_at'] ?? null,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['updated_ts']),
            'updated_by' => $updater === false ? null : (string) $updater['fullname'],
        ]);
    }

    // =========================================================================
    // Validation (pure: no network, no writes)
    // =========================================================================
    /** @return array{config: ?array, errors: array<string,string>} */
    public function validateSmtp(array $input): array {
        $errors = [];
        $strict = !self::isDevelopment();
        $text = static fn (string $key): string => is_string($input[$key] ?? null) ? $input[$key] : '';

        $host = strtolower(trim($text('host')));

        if ($host === '') {
            $errors['host'] = 'Enter the SMTP host.';
        } elseif (!self::validHost($host)) {
            $errors['host'] = 'Enter a valid host name or IP address.';
        }

        $portRaw = $input['port'] ?? '';
        $port = (is_int($portRaw) || (is_string($portRaw) && ctype_digit(trim($portRaw))))
            ? (int) trim((string) $portRaw) : 0;

        if ($port < 1 || $port > 65535) {
            $errors['port'] = 'Enter a port between 1 and 65535.';
        } elseif ($strict && !in_array($port, self::PRODUCTION_PORTS, true)) {
            $errors['port'] = 'Use a standard SMTP port: 25, 465, 587 or 2525.';
        }

        $encryption = strtolower(trim($text('encryption')));

        if (!in_array($encryption, self::ENCRYPTIONS, true)) {
            $errors['encryption'] = 'Choose an encryption method.';
        } elseif ($strict && $encryption === 'none') {
            $errors['encryption'] = 'Unencrypted SMTP is not allowed in production. Choose TLS or SSL.';
        }

        $username = trim($text('username'));

        if (strlen($username) > 255 || preg_match('/[\x00-\x1F\x7F]/', $username)) {
            $errors['username'] = 'Enter a valid username.';
        }

        $replacement = $text('password');

        if (strlen($replacement) > 512 || str_contains($replacement, "\0")) {
            $errors['password'] = 'This password is not valid.';
        }

        $fromName = trim((string) preg_replace('/\s+/u', ' ',
            (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text('from_name'))
        ));

        if ($fromName === '') {
            $errors['from_name'] = 'Enter the sender name.';
        } elseif (mb_strlen($fromName) > 100) {
            $errors['from_name'] = 'Sender name is too long.';
        }

        $fromAddress = strtolower(trim($text('from_address')));

        if ($fromAddress === '' || strlen($fromAddress) > 254
            || !filter_var($fromAddress, FILTER_VALIDATE_EMAIL)
        ) {
            $errors['from_address'] = 'Enter a valid sender email address.';
        }

        if (!isset($errors['host']) && $strict) {
            $policy = self::hostPolicyError($host);

            if ($policy !== null) {
                $errors['host'] = $policy;
            }
        }

        if ($errors) {
            return ['config' => null, 'errors' => $errors];
        }

        // A blank password keeps the one currently in use, but only while the server and account
        // are unchanged. A saved password is never sent to a different host or username.
        $password = '';

        if ($username !== '') {
            try {
                $current = $this->smtpEffective();
            } catch (\Throwable) {
                $current = null; // incomplete or unreadable: nothing to carry over
            }

            if ($replacement !== '') {
                $password = $replacement;
            } elseif ($current !== null && $current['password'] !== ''
                && strtolower($current['host']) === $host && (int) $current['port'] === $port
                && $current['username'] === $username
            ) {
                $password = $current['password'];
            } else {
                return ['config' => null, 'errors' => ['password' => 'Enter the SMTP password.']];
            }
        }

        return ['config' => [
            'host' => $host,
            'port' => $port,
            'encryption' => $encryption,
            'username' => $username,
            'password' => $password,
            'from_name' => $fromName,
            'from_address' => $fromAddress,
        ], 'errors' => []];
    }

        // =========================================================================
    // Non-mutating action
    // =========================================================================
    /** Sends one real message to $toEmail using the proposed values. Saves nothing. */
    public function testSmtp(string $toEmail, array $input): array {
        $checked = $this->validateSmtp($input);

        if ($checked['errors']) {
            return $this->failure($checked['errors']);
        }

        $mailer = new SmtpMailer($checked['config']);

        try {
            $mailer->verify();
        } catch (\RuntimeException $e) {
            return $this->failure(['general' => $e->getMessage()]);
        }

        try {
            $mailer->send($toEmail, 'Anime Nigeria email test',
                '<p>This is a test email from Anime Nigeria.</p>'
                . '<p>If you can read this, the SMTP settings you entered work.</p>'
            );
        } catch (\RuntimeException) {
            return $this->failure(['general' =>
                'The server accepted the connection but refused the message. Check the sender address.'
            ]);
        }

        return ['success' => true, 'errors' => [], 'view' => null];
    }

    // =========================================================================
    // Protected mutations: prepare (no writes) / commit (inside the caller's transaction).
    // Only ProtectedChangeService calls these.
    // =========================================================================
    /** Validates and CONNECTS first, so settings that don't work never replace the ones in use. */
    public function prepareSmtpUpdate(array $input): array {
        $checked = $this->validateSmtp($input);

        if ($checked['errors']) {
            return ['errors' => $checked['errors'], 'reason' => 'validation'];
        }

        $config = $checked['config'];

        if ($config['password'] !== '' && !SecretBox::isConfigured()) {
            return ['errors' => ['general' => 'Passwords can’t be stored until a valid APP_KEY is set on the server.'],
                'reason' => 'validation'];
        }

        try {
            (new SmtpMailer($config))->verify();
        } catch (\RuntimeException $e) {
            return ['errors' => ['general' => $e->getMessage()], 'reason' => 'connection'];
        }

        $source = $this->settings->find(self::SMTP) === null ? 'environment' : 'database';

        try {
            $current = $this->smtpEffective();
        } catch (\Throwable) {
            $current = null;
        }

        $changed = [];

        if ($current === null || strtolower($current['host']) !== $config['host']
            || (int) $current['port'] !== $config['port'] || $current['encryption'] !== $config['encryption']
        ) {
            $changed[] = 'connection';
        }

        if ($current === null || $current['username'] !== $config['username'] || $current['password'] !== $config['password']) {
            $changed[] = 'credentials';
        }

        if ($current === null || $current['from_name'] !== $config['from_name']
            || strtolower($current['from_address']) !== $config['from_address']
        ) {
            $changed[] = 'sender';
        }

        if (!$changed) {
            if ($source === 'database') {
                return ['errors' => ['general' => 'There are no changes to save.'], 'reason' => 'validation'];
            }

            $changed[] = 'source'; // identical values, but now stored here instead of the environment
        }

        return ['errors' => [], 'context' => ['config' => $config, 'changed' => $changed, 'source_before' => $source]];
    }

    public function commitSmtpUpdate(array $context, int $adminId): array {
        $config = $context['config'];
        $secret = $config['password'] === ''
            ? null : SecretBox::make()->encrypt($config['password'], self::SECRET_CONTEXT);

        $this->settings->save(self::SMTP, json_encode([
            'host' => $config['host'],
            'port' => $config['port'],
            'encryption' => $config['encryption'],
            'username' => $config['username'],
            'from_name' => $config['from_name'],
            'from_address' => $config['from_address'],
            'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], JSON_THROW_ON_ERROR), $secret, $adminId);

        $labels = [
            'connection' => 'Server connection settings (host, port or encryption)',
            'credentials' => 'Sign-in credentials',
            'sender' => 'Sender name or address',
            'source' => 'Settings are now stored in the admin console instead of the server environment',
        ];

        return [
            'summary' => array_map(static fn (string $key): string => $labels[$key], $context['changed']),
            'metadata' => ['changed' => $context['changed'], 'source_before' => $context['source_before']],
        ];
    }

    public function prepareSmtpReset(): array {
        $row = $this->settings->find(self::SMTP);

        if ($row === null) {
            return ['errors' => ['general' => 'There are no saved settings to reset.'], 'reason' => 'validation'];
        }

        try {
            $this->readSmtpOverride($row);
            $readable = true;
        } catch (\Throwable) {
            $readable = false;
        }

        // A working override is never removed if that would leave the app with no mail settings.
        if ($readable && !self::smtpComplete($this->smtpFromEnvironment())) {
            return ['errors' => ['general' =>
                'The deployment has no default SMTP settings to fall back to, so these settings can’t be removed.'],
                'reason' => 'validation'];
        }

        return ['errors' => [], 'context' => null];
    }

    public function commitSmtpReset(): array {
        $this->settings->delete(self::SMTP);

        return [
            'summary' => ['Saved SMTP settings were removed. The server’s default email settings now apply.'],
            'metadata' => [],
        ];
    }

    public function prepareMaintenanceUpdate(array $input): array {
        $current = $this->maintenanceState();
        $errors = [];
        $enabled = $input['enabled'] ?? null;

        if (!is_bool($enabled)) {
            $errors['enabled'] = 'Choose whether maintenance mode is on.';
        }

        $message = self::cleanMessage(is_string($input['message'] ?? null) ? $input['message'] : '');

        if (mb_strlen($message) > self::MAINTENANCE_MESSAGE_MAX) {
            $errors['message'] = 'The message is too long (' . self::MAINTENANCE_MESSAGE_MAX . ' characters at most).';
        }

        if ($message === '') {
            $message = self::DEFAULT_MAINTENANCE_MESSAGE;
        }

        if (!$errors && $enabled === $current['enabled'] && $message === $current['message']) {
            $errors['general'] = 'There are no changes to save.';
        }

        if ($errors) {
            return ['errors' => $errors, 'reason' => 'validation'];
        }

        return ['errors' => [], 'context' => [
            'enabled' => $enabled,
            'message' => $message,
            'previous_enabled' => $current['enabled'],
            'message_changed' => $message !== $current['message'],
        ]];
    }

    public function commitMaintenanceUpdate(array $context, int $adminId): array {
        $this->settings->save(self::MAINTENANCE, json_encode(
            ['enabled' => $context['enabled'], 'message' => $context['message']], JSON_THROW_ON_ERROR
        ), null, $adminId);

        $summary = [];

        if ($context['enabled'] !== $context['previous_enabled']) {
            $summary[] = $context['enabled'] ? 'Maintenance mode was turned on' : 'Maintenance mode was turned off';
        }

        if ($context['message_changed']) {
            $summary[] = 'The maintenance message was updated';
        }

        return ['summary' => $summary, 'metadata' => [
            'enabled' => $context['enabled'],
            'previous_enabled' => $context['previous_enabled'],
            'message_changed' => $context['message_changed'],
        ]];
    }

    /** Console recovery only (bin/system-config-recover.php). Not reachable from the web. */
    public function recoverSmtp(): void {
        $this->settings->delete(self::SMTP);
    }

    public function recoverMaintenanceOff(): void {
        $state = $this->maintenanceState();
        $this->settings->save(self::MAINTENANCE, json_encode(
            ['enabled' => false, 'message' => $state['message']], JSON_THROW_ON_ERROR
        ), null, null);
    }

    // =========================================================================
    // Google sign-in (OAuth) credentials
    // The redirect URI is deliberately NOT editable here: it is deployment configuration
    // (GOOGLE_REDIRECT_URI, else APP_URL + /auth/google/callback) and a wrong value would send
    // sign-in codes somewhere else.
    //
    // PRECEDENCE: a readable saved override wins; an unreadable one is an error (never a silent
    // fallback); with no override the GOOGLE_* environment values apply. Nothing is cached.
    // =========================================================================
    /** @throws \RuntimeException when Google sign-in is not configured or the override is unreadable. */
    public function googleOAuthEffective(): array {
        $row = $this->settings->find(self::GOOGLE);
        $config = $row !== null ? $this->readGoogleOverride($row) : $this->googleFromEnvironment();

        if ($config['client_id'] === '' || $config['client_secret'] === '') {
            throw new \RuntimeException('Google sign-in is not configured.');
        }

        return $config + ['redirect_uri' => $this->googleRedirect()['uri']];
    }

    /** Safe view for the admin UI. The secret is never included, only whether one is set. */
    public function googleOAuthView(): array {
        $row = $this->settings->find(self::GOOGLE);

        if ($row === null) {
            $env = $this->googleFromEnvironment();
            $complete = $env['client_id'] !== '' && $env['client_secret'] !== '';

            return $this->googleViewFrom($env, 'environment', $complete ? 'environment' : 'not_configured',
                $env['client_secret'] !== '');
        }

        $status = 'configured';

        try {
            $config = $this->readGoogleOverride($row);
        } catch (\Throwable) {
            $status = 'unreadable';
            $stored = json_decode((string) $row['settings'], true);
            $config = is_array($stored) ? $stored : [];
        }

        $updater = $row['updated_by'] !== null ? $this->users->findById((int) $row['updated_by']) : false;

        return $this->googleViewFrom($config, 'database', $status, $row['secret'] !== null, [
            'verified_at' => $config['verified_at'] ?? null,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['updated_ts']),
            'updated_by' => $updater === false ? null : (string) $updater['fullname'],
        ]);
    }

    /** @return array{config: ?array, errors: array<string,string>} Pure validation: no network, no writes. */
    public function validateGoogle(array $input): array {
        $errors = [];
        $clientId = is_string($input['client_id'] ?? null) ? trim($input['client_id']) : '';
        $replacement = is_string($input['client_secret'] ?? null) ? trim($input['client_secret']) : '';

        if ($clientId === '') {
            $errors['client_id'] = 'Enter the Google client ID.';
        } elseif (!preg_match('/^[A-Za-z0-9._-]{10,200}\.apps\.googleusercontent\.com$/D', $clientId)) {
            $errors['client_id'] = 'This doesn’t look like a Google client ID. It ends in .apps.googleusercontent.com.';
        }

        if ($replacement !== '' && !preg_match('/^[\x21-\x7E]{8,256}$/D', $replacement)) {
            $errors['client_secret'] = 'This client secret doesn’t look valid.';
        }

        if ($errors) {
            return ['config' => null, 'errors' => $errors];
        }

        $secret = $replacement;

        if ($secret === '') {
            // A saved secret belongs to ONE client: it is only carried over while the client ID is unchanged.
            try {
                $current = $this->googleOAuthEffective();
            } catch (\Throwable) {
                $current = null;
            }

            if ($current === null || strcasecmp($current['client_id'], $clientId) !== 0 || $current['client_secret'] === '') {
                return ['config' => null, 'errors' => ['client_secret' => 'Enter the client secret for this client ID.']];
            }

            $secret = $current['client_secret'];
        }

        return ['config' => ['client_id' => $clientId, 'client_secret' => $secret], 'errors' => []];
    }

    /** Non-mutating: asks Google whether it accepts the proposed credentials. Saves nothing. */
    public function testGoogle(array $input): array {
        $checked = $this->validateGoogle($input);

        if ($checked['errors']) {
            return $this->failure($checked['errors']);
        }

        $status = (new GoogleClient($checked['config'] + ['redirect_uri' => $this->googleRedirect()['uri']]))->verifyCredentials();

        return match ($status) {
            'rejected' => $this->failure(['general' => 'Google rejected this client ID or secret.']),
            'unconfirmed' => $this->failure(['general' =>
                'We couldn’t confirm these credentials with Google. Check the server’s internet access and try again.']),
            default => ['success' => true, 'errors' => [], 'view' => null, 'result' => $status],
        };
    }

    /** Validates and asks Google FIRST, so credentials that don't work never replace the ones in use. */
    public function prepareGoogleUpdate(array $input): array {
        $checked = $this->validateGoogle($input);

        if ($checked['errors']) {
            return ['errors' => $checked['errors'], 'reason' => 'validation'];
        }

        $config = $checked['config'];

        if (!SecretBox::isConfigured()) {
            return ['errors' => ['general' => 'The client secret can’t be stored until a valid APP_KEY is set on the server.'],
                'reason' => 'validation'];
        }

        $status = (new GoogleClient($config + ['redirect_uri' => $this->googleRedirect()['uri']]))->verifyCredentials();

        if ($status === 'rejected') {
            return ['errors' => ['general' => 'Google rejected this client ID or secret. Nothing was changed.'],
                'reason' => 'connection'];
        }

        if ($status === 'unconfirmed') {
            return ['errors' => ['general' =>
                'We couldn’t confirm these credentials with Google, so nothing was changed. Check the server’s internet access and try again.'],
                'reason' => 'connection'];
        }

        $source = $this->settings->find(self::GOOGLE) === null ? 'environment' : 'database';

        try {
            $current = $this->googleOAuthEffective();
        } catch (\Throwable) {
            $current = null;
        }

        $changed = [];

        if ($current === null || strcasecmp($current['client_id'], $config['client_id']) !== 0) {
            $changed[] = 'client_id';
        }

        if ($current === null || !hash_equals($current['client_secret'], $config['client_secret'])) {
            $changed[] = 'client_secret';
        }

        if (!$changed) {
            if ($source === 'database') {
                return ['errors' => ['general' => 'There are no changes to save.'], 'reason' => 'validation'];
            }

            $changed[] = 'source'; // identical values, but now stored here instead of the environment
        }

        return ['errors' => [], 'context' => ['config' => $config, 'changed' => $changed, 'source_before' => $source]];
    }

    public function commitGoogleUpdate(array $context, int $adminId): array {
        $config = $context['config'];

        $this->settings->save(self::GOOGLE, json_encode([
            'client_id' => $config['client_id'],
            'verified_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ], JSON_THROW_ON_ERROR), SecretBox::make()->encrypt($config['client_secret'], self::GOOGLE_SECRET_CONTEXT), $adminId);

        $labels = [
            'client_id' => 'Google client ID',
            'client_secret' => 'Google client secret',
            'source' => 'Settings are now stored in the admin console instead of the server environment',
        ];

        return [
            'summary' => array_map(static fn (string $key): string => $labels[$key], $context['changed']),
            'metadata' => ['changed' => $context['changed'], 'source_before' => $context['source_before']],
        ];
    }

    public function prepareGoogleReset(): array {
        $row = $this->settings->find(self::GOOGLE);

        if ($row === null) {
            return ['errors' => ['general' => 'There are no saved settings to reset.'], 'reason' => 'validation'];
        }

        try {
            $this->readGoogleOverride($row);
            $readable = true;
        } catch (\Throwable) {
            $readable = false;
        }

        $env = $this->googleFromEnvironment();

        // A working override is never removed if that would switch Google sign-in off.
        if ($readable && ($env['client_id'] === '' || $env['client_secret'] === '')) {
            return ['errors' => ['general' =>
                'The deployment has no default Google credentials to fall back to, so these settings can’t be removed.'],
                'reason' => 'validation'];
        }

        return ['errors' => [], 'context' => null];
    }

    public function commitGoogleReset(): array {
        $this->settings->delete(self::GOOGLE);

        return [
            'summary' => ['Saved Google sign-in settings were removed. The server’s default settings now apply.'],
            'metadata' => [],
        ];
    }

    /** Console recovery only (bin/system-config-recover.php). Not reachable from the web. */
    public function recoverGoogle(): void {
        $this->settings->delete(self::GOOGLE);
    }

    private function googleFromEnvironment(): array {
        return [
            'client_id' => trim((string) Config::get('GOOGLE_CLIENT_ID', '')),
            'client_secret' => (string) Config::get('GOOGLE_CLIENT_SECRET', ''),
        ];
    }

    /** @return array{uri:string, from:string, warning:bool} */
    private function googleRedirect(): array {
        $derived = rtrim((string) Config::get('APP_URL', ''), '/') . '/auth/google/callback';
        $configured = trim((string) Config::get('GOOGLE_REDIRECT_URI', ''));

        if ($configured === '') {
            return ['uri' => $derived, 'from' => 'derived', 'warning' => false];
        }

        return ['uri' => $configured, 'from' => 'environment',
            'warning' => strcasecmp(rtrim($configured, '/'), $derived) !== 0];
    }

    /** @throws \RuntimeException when the row is malformed or the secret cannot be decrypted. */
    private function readGoogleOverride(array $row): array {
        $stored = json_decode((string) $row['settings'], true);

        if (!is_array($stored) || !isset($stored['client_id'])) {
            throw new \RuntimeException('Saved Google settings are unreadable.');
        }

        return [
            'client_id' => (string) $stored['client_id'],
            'client_secret' => $row['secret'] === null || $row['secret'] === ''
                ? '' : SecretBox::make()->decrypt((string) $row['secret'], self::GOOGLE_SECRET_CONTEXT),
            'verified_at' => $stored['verified_at'] ?? null,
        ];
    }

    private function googleViewFrom(array $config, string $source, string $status, bool $secretSet, array $meta = []): array {
        $redirect = $this->googleRedirect();

        return [
            'source' => $source,
            'status' => $status,
            'client_id' => (string) ($config['client_id'] ?? ''),
            'secret_set' => $secretSet,
            'redirect_uri' => $redirect['uri'],
            'redirect_from' => $redirect['from'],
            'redirect_warning' => $redirect['warning'],
            'can_store_secrets' => SecretBox::isConfigured(),
            'verified_at' => $meta['verified_at'] ?? null,
            'updated_at' => $meta['updated_at'] ?? null,
            'updated_by' => $meta['updated_by'] ?? null,
        ];
    }

    // =========================================================================
    // Maintenance state
    // =========================================================================
    /**
     * Read on every member request, so it is one primary-key lookup and deliberately NOT cached:
     * a cache could leave the app stuck in maintenance. A row that cannot be read is treated as
     * "off" (and reported as unreadable) rather than locking every member out on corrupt data.
     */
    public function maintenanceState(): array {
        $default = ['enabled' => false, 'message' => self::DEFAULT_MAINTENANCE_MESSAGE, 'readable' => true];
        $row = $this->settings->find(self::MAINTENANCE);

        if ($row === null) {
            return $default;
        }

        $stored = json_decode((string) $row['settings'], true);

        if (!is_array($stored) || !array_key_exists('enabled', $stored)) {
            return ['readable' => false] + $default;
        }

        $message = is_string($stored['message'] ?? null) ? trim($stored['message']) : '';

        return [
            'enabled' => $stored['enabled'] === true,
            'message' => $message !== '' ? $message : self::DEFAULT_MAINTENANCE_MESSAGE,
            'readable' => true,
        ];
    }

    public function maintenanceView(): array {
        $state = $this->maintenanceState();
        $row = $this->settings->find(self::MAINTENANCE);
        $updater = $row !== null && $row['updated_by'] !== null ? $this->users->findById((int) $row['updated_by']) : false;

        return $state + [
            'updated_at' => $row === null ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row['updated_ts']),
            'updated_by' => $updater === false ? null : (string) $updater['fullname'],
            'max_length' => self::MAINTENANCE_MESSAGE_MAX,
        ];
    }

    private static function cleanMessage(string $value): string {
        $value = str_replace(["\r\n", "\r"], "\n", $value);
        $value = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]+/u', '', $value);
        $value = (string) preg_replace("/\n{3,}/", "\n\n", $value);
        return trim($value);
    }

    // =========================================================================
    // Internals
    // =========================================================================
    private function failure(array $errors): array {
        return ['success' => false, 'errors' => $errors, 'view' => null];
    }

    private function smtpFromEnvironment(): array {
        $encryption = strtolower(trim((string) Config::get('MAIL_ENCRYPTION', '')));

        return [
            'host' => trim((string) Config::get('MAIL_HOST', '')),
            'port' => (int) Config::get('MAIL_PORT', 0),
            'encryption' => in_array($encryption, ['tls', 'ssl'], true) ? $encryption : 'none',
            'username' => (string) Config::get('MAIL_USERNAME', ''),
            'password' => (string) Config::get('MAIL_PASSWORD', ''),
            'from_name' => (string) Config::get('MAIL_FROM_NAME', ''),
            'from_address' => (string) Config::get('MAIL_FROM_ADDRESS', ''),
        ];
    }

    /** @throws \RuntimeException when the row is malformed or the secret cannot be decrypted. */
    private function readSmtpOverride(array $row): array {
        $stored = json_decode((string) $row['settings'], true);

        if (!is_array($stored)) {
            throw new \RuntimeException('Saved mail settings are unreadable.');
        }

        foreach (['host', 'port', 'encryption', 'username', 'from_name', 'from_address'] as $key) {
            if (!array_key_exists($key, $stored)) {
                throw new \RuntimeException('Saved mail settings are unreadable.');
            }
        }

        return [
            'host' => (string) $stored['host'],
            'port' => (int) $stored['port'],
            'encryption' => (string) $stored['encryption'],
            'username' => (string) $stored['username'],
            'password' => $row['secret'] === null || $row['secret'] === ''
                ? '' : SecretBox::make()->decrypt((string) $row['secret'], self::SECRET_CONTEXT),
            'from_name' => (string) $stored['from_name'],
            'from_address' => (string) $stored['from_address'],
            'verified_at' => $stored['verified_at'] ?? null,
        ];
    }

    private function smtpViewFrom(array $config, string $source, string $status, bool $passwordSet,
        array $meta = []
    ): array {
        $port = (int) ($config['port'] ?? 0);
        $encryption = (string) ($config['encryption'] ?? 'tls');

        return [
            'source' => $source,
            'status' => $status,
            'host' => (string) ($config['host'] ?? ''),
            'port' => $port > 0 ? (string) $port : '',
            'encryption' => in_array($encryption, self::ENCRYPTIONS, true) ? $encryption : 'tls',
            'username' => (string) ($config['username'] ?? ''),
            'from_name' => (string) ($config['from_name'] ?? ''),
            'from_address' => (string) ($config['from_address'] ?? ''),
            'password_set' => $passwordSet,
            'can_store_secrets' => SecretBox::isConfigured(),
            'verified_at' => $meta['verified_at'] ?? null,
            'updated_at' => $meta['updated_at'] ?? null,
            'updated_by' => $meta['updated_by'] ?? null,
        ];
    }

    private static function smtpComplete(array $config): bool {
        return $config['host'] !== '' && (int) $config['port'] > 0 && $config['from_address'] !== '';
    }

    private static function isDevelopment(): bool {
        return in_array(strtolower((string) Config::get('APP_ENV', 'production')),
            self::DEV_ENVIRONMENTS, true
        );
    }

    private static function validHost(string $host): bool {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return (bool) preg_match(
            '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host
        );
    }

    /** Production only: the server may not be pointed at private or reserved addresses. */
    private static function hostPolicyError(string $host): ?string {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $ips = @gethostbynamel($host) ?: [];

            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $record) {
                if (isset($record['ipv6'])) {
                    $ips[] = $record['ipv6'];
                }
            }
        }

        if (!$ips) {
            return 'This host could not be found.';
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return 'This host points to a private or reserved address, which is not allowed.';
            }
        }

        return null;
    }
    // =========================================================================
    // ANAA communications mail limits
    // =========================================================================
    public function mailLimitsEffective(): array {
        $row = $this->settings->find(self::ANAA_MAIL);

        if ($row === null) {
            return $this->mailLimitsFromEnvironment();
        }

        try {
            return $this->readMailLimitsOverride($row);
        } catch (\Throwable) {
            // An unreadable saved override is not silently replaced at send time.
            throw new \RuntimeException('Saved ANAA mail limits are unreadable.');
        }
    }

    public function mailLimitsView(): array {
        $env = $this->mailLimitsFromEnvironment();
        $row = $this->settings->find(self::ANAA_MAIL);

        if ($row === null) {
            return $env + [
                'source' => 'environment',
                'status' => 'default',
                'updated_at' => null,
                'updated_by' => null,
            ];
        }

        try {
            $limits = $this->readMailLimitsOverride($row);
            $status = 'configured';
        } catch (\Throwable) {
            $limits = $env;
            $status = 'unreadable';
        }

        $updater = $row['updated_by'] !== null ? $this->users->findById((int) $row['updated_by']) : false;

        return $limits + [
            'source' => 'database',
            'status' => $status,
            'updated_at' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['updated_ts']),
            'updated_by' => $updater === false ? null : (string) $updater['fullname'],
        ];
    }

    public function prepareMailLimitsUpdate(array $input): array {
        $current = $this->mailLimitsView();
        $errors = [];

        $daily = $this->integerField($input, 'daily');
        $reserved = $this->integerField($input, 'reserved');
        $perRun = $this->integerField($input, 'per_run');

        if ($daily === null || $daily < 1 || $daily > 100000) {
            $errors['daily'] = 'Enter a daily limit from 1 to 100,000.';
        }

        if ($reserved === null || $reserved < 0 || $reserved >= ($daily ?? 0)) {
            $errors['reserved'] = 'Enter a reserved amount below the daily limit.';
        }

        if ($perRun === null || $perRun < 1 || $perRun > 1000) {
            $errors['per_run'] = 'Enter a per-run limit from 1 to 1,000.';
        }

        if (!$errors && $daily === (int) $current['daily']
            && $reserved === (int) $current['reserved']
            && $perRun === (int) $current['per_run']) {
            $errors['general'] = 'There are no changes to save.';
        }

        if ($errors) {
            return ['errors' => $errors, 'reason' => 'validation'];
        }

        $limits = ['daily' => $daily, 'reserved' => $reserved, 'per_run' => $perRun];

        return ['errors' => [], 'context' => [
            'limits' => $limits,
            'previous' => [
                'daily' => (int) $current['daily'],
                'reserved' => (int) $current['reserved'],
                'per_run' => (int) $current['per_run'],
            ],
        ]];
    }

    public function commitMailLimitsUpdate(array $context, int $adminId): array {
        $limits = $context['limits'];
        $previous = $context['previous'];

        $this->settings->save(self::ANAA_MAIL, json_encode($limits, JSON_THROW_ON_ERROR), null, $adminId);

        $changed = [];
        foreach (['daily', 'reserved', 'per_run'] as $key) {
            if ($limits[$key] !== $previous[$key]) {
                $changed[] = $key;
            }
        }

        if ($previous === $this->mailLimitsFromEnvironment()) {
            $changed[] = 'source';
        }

        $labels = [
            'daily' => 'Rolling email daily limit',
            'reserved' => 'Reserved security email allowance',
            'per_run' => 'Emails allowed per dispatcher run',
            'source' => 'Mail limits are now stored in the admin console instead of the server environment',
        ];

        return [
            'summary' => array_values(array_map(static fn (string $key): string => $labels[$key], array_unique($changed))),
            'metadata' => ['changed' => array_values(array_unique($changed)), 'reason' => 'admin_update'],
        ];
    }

    public function prepareMailLimitsReset(): array {
        $row = $this->settings->find(self::ANAA_MAIL);

        if ($row === null) {
            return ['errors' => ['general' => 'There are no saved mail limits to reset.'], 'reason' => 'validation'];
        }

        return ['errors' => [], 'context' => null];
    }

    public function commitMailLimitsReset(): array {
        $this->settings->delete(self::ANAA_MAIL);

        return [
            'summary' => ['Saved ANAA mail limits were removed. The server environment defaults now apply.'],
            'metadata' => ['reason' => 'reset'],
        ];
    }

    private function mailLimitsFromEnvironment(): array {
        return [
            'daily' => max(0, (int) Config::get('ANAA_MAIL_DAILY_LIMIT', 450)),
            'reserved' => max(0, (int) Config::get('ANAA_MAIL_RESERVED', 100)),
            'per_run' => max(1, (int) Config::get('ANAA_MAIL_PER_RUN', 20)),
        ];
    }

    private function readMailLimitsOverride(array $row): array {
        $stored = json_decode((string) $row['settings'], true);

        if (!is_array($stored)
            || !isset($stored['daily'], $stored['reserved'], $stored['per_run'])
            || !is_int($stored['daily']) || !is_int($stored['reserved']) || !is_int($stored['per_run'])
            || $stored['daily'] < 1 || $stored['daily'] > 100000
            || $stored['reserved'] < 0 || $stored['reserved'] >= $stored['daily']
            || $stored['per_run'] < 1 || $stored['per_run'] > 1000
        ) {
            throw new \RuntimeException('Saved ANAA mail limits are unreadable.');
        }

        return [
            'daily' => $stored['daily'],
            'reserved' => $stored['reserved'],
            'per_run' => $stored['per_run'],
        ];
    }

    private function integerField(array $input, string $key): ?int {
        $value = $input[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^\d+$/', trim($value))) {
            return (int) trim($value);
        }

        return null;
    }
}