<?php
$page_title       = 'Settings';
$page_description = 'Manage your account security, notifications and personal preferences.';

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Settings', 'url' => null],
];

$page_key = 'settings';
require_once __DIR__ . '/partials/header.php';

$settingsPrefs = \App\Services\PreferencesService::make()->forUser((int) $user['id']);

// System Configuration is administrators only. Moderators never get this markup, and the API
// refuses them as well.
$isAdmin = ($user['role'] ?? '') === 'admin';
$smtpView = null;
$maintenanceView = null;
$googleView = null;

if ($isAdmin) {
    try {
        $smtpView = \App\Services\SystemConfigService::make()->smtpView();
        $maintenanceView = \App\Services\SystemConfigService::make()->maintenanceView();
        $googleView = \App\Services\SystemConfigService::make()->googleOAuthView();
    } catch (\Throwable $e) {
        \App\Core\Logger::error($e);
    }
}

$smtpEncryptionLabels = ['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL (SMTPS)', 'none' => 'None'];

if (!function_exists('akd_admin_settings_field')) {
    /** One labelled admin text field with an error slot. $attrs is trusted static markup. */
    function akd_admin_settings_field(string $name, string $label, string $id, string $value,
        string $type = 'text', string $attrs = '', string $hint = '', bool $toggle = false,
        string $extraClass = ''
    ): void {
        $describedBy = ($hint !== '' ? $id . '-hint ' : '') . $id . '-error';
        ?>
        <div class="akd-admin-field<?= $extraClass !== '' ? ' ' . htmlspecialchars($extraClass) : '' ?>" data-field="<?= htmlspecialchars($name) ?>">
            <label class="akd-admin-field__label" for="<?= htmlspecialchars($id) ?>"><?= htmlspecialchars($label) ?></label>
            <div class="akd-admin-field__control">
                <input type="<?= htmlspecialchars($type) ?>" id="<?= htmlspecialchars($id) ?>"
                    name="<?= htmlspecialchars($name) ?>"
                    class="akd-admin-field__input<?= $toggle ? ' akd-admin-field__input--toggle' : '' ?>"
                    value="<?= htmlspecialchars($value) ?>" <?= $attrs ?>
                    aria-describedby="<?= htmlspecialchars($describedBy) ?>"
                >
                <?php if ($toggle): ?>
                    <button type="button" class="akd-admin-field__toggle" data-password-toggle aria-label="Show password">
                        <i class="fa-solid fa-eye" aria-hidden="true"></i>
                    </button>
                <?php endif; ?>
            </div>
            <?php if ($hint !== ''): ?>
                <p class="akd-admin-field__hint" id="<?= htmlspecialchars($id) ?>-hint" data-field-hint><?= htmlspecialchars($hint) ?></p>
            <?php endif; ?>
            <p class="akd-admin-field__error" id="<?= htmlspecialchars($id) ?>-error" data-field-error aria-live="polite"></p>
        </div>
        <?php
    }
}
?>

<main class="akd-content">
    <?php require __DIR__ . '/partials/page-header.php'; ?>

    <?php /* akd-admin-profile supplies the section layout and container queries shared with the Profile page. */ ?>
    <div class="akd-admin-profile akd-admin-settings" data-settings-root data-settings-endpoint="/admin/api/settings">

        <section class="akd-admin-section" aria-labelledby="adminSecurityTitle">
            <div class="akd-admin-section__intro">
                <h2 class="akd-admin-section__title" id="adminSecurityTitle">Account &amp; Security</h2>
                <p class="akd-admin-section__desc">Protect how you sign in and review the devices signed in to your account.</p>
            </div>
            <div class="akd-admin-settings__list">
                <?php require __DIR__ . '/../../includes/settings/security-rows.php'; ?>
            </div>
        </section>

        <section class="akd-admin-section" aria-labelledby="adminNotificationsTitle">
            <div class="akd-admin-section__intro">
                <h2 class="akd-admin-section__title" id="adminNotificationsTitle">Notifications &amp; Email</h2>
                <p class="akd-admin-section__desc">These apply to your own account. Security messages can't be turned off.</p>
            </div>
            <div class="akd-admin-settings__list">
                <?php require __DIR__ . '/../../includes/settings/notification-rows.php'; ?>
            </div>
        </section>

        <section class="akd-admin-section" aria-labelledby="adminPreferencesTitle">
            <div class="akd-admin-section__intro">
                <h2 class="akd-admin-section__title" id="adminPreferencesTitle">Preferences</h2>
                <p class="akd-admin-section__desc">Times across the app are shown in your time zone.</p>
            </div>
            <div class="akd-admin-settings__list">
                <?php require __DIR__ . '/../../includes/settings/timezone-row.php'; ?>
            </div>
        </section>

        <?php if ($isAdmin): ?>
            <div class="akd-admin-settings__divider">
                <span>System Configuration</span>
                <span>Administrators only</span>
            </div>

            <?php if ($smtpView === null): ?>
                <section class="akd-admin-section" aria-labelledby="adminSmtpTitle">
                    <div class="akd-admin-section__intro">
                        <h2 class="akd-admin-section__title" id="adminSmtpTitle">Email delivery</h2>
                    </div>
                    <div class="akd-admin-note">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <p>The email settings could not be loaded. Reload the page to try again.</p>
                    </div>
                </section>
            <?php else: ?>
                <section class="akd-admin-section" aria-labelledby="adminSmtpTitle"
                    data-smtp-config='<?= htmlspecialchars(json_encode($smtpView, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8') ?>'
                >
                    <div class="akd-admin-section__intro">
                        <h2 class="akd-admin-section__title" id="adminSmtpTitle">Email delivery</h2>
                        <p class="akd-admin-section__desc">The SMTP server used for every email the app sends, including sign-up and password reset emails.</p>
                        <p class="akd-admin-status" data-smtp-status hidden>
                            <span class="akd-admin-status__dot" aria-hidden="true"></span>
                            <span data-smtp-status-text></span>
                        </p>
                        <p class="akd-admin-section__desc" data-smtp-meta></p>
                    </div>

                    <form class="akd-admin-form" id="adminSmtpForm" novalidate autocomplete="off">
                        <p class="akd-admin-form__alert" role="alert" data-smtp-error hidden></p>

                        <div class="akd-admin-form__grid">
                            <?php akd_admin_settings_field('host', 'SMTP host', 'adminSmtpHost', $smtpView['host'], 'text',
                                'maxlength="253" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="smtp.example.com"'); ?>
                            <?php akd_admin_settings_field('port', 'Port', 'adminSmtpPort', $smtpView['port'], 'text',
                                'inputmode="numeric" maxlength="5" autocomplete="off" placeholder="587"'); ?>

                            <div class="akd-admin-field" data-field="encryption">
                                <span class="akd-admin-field__label" id="adminSmtpEncryption-label">Encryption</span>
                                <div class="akd-select" data-select>
                                    <button type="button" class="akd-admin-field__input akd-select__trigger"
                                        aria-haspopup="listbox" aria-expanded="false" aria-labelledby="adminSmtpEncryption-label"
                                    >
                                        <span class="akd-select__label" data-select-label><?= htmlspecialchars($smtpEncryptionLabels[$smtpView['encryption']] ?? 'TLS (STARTTLS)') ?></span>
                                        <i class="fa-solid fa-chevron-down akd-select__chevron" aria-hidden="true"></i>
                                    </button>
                                </div>
                                <p class="akd-admin-field__error" data-field-error aria-live="polite"></p>
                            </div>

                            <?php akd_admin_settings_field('username', 'Username', 'adminSmtpUsername', $smtpView['username'], 'text',
                                'maxlength="255" autocomplete="off" autocapitalize="none" spellcheck="false"',
                                'Leave empty if the server needs no sign-in.'); ?>

                            <?php akd_admin_settings_field('password', 'Password', 'adminSmtpPassword', '', 'password',
                                'maxlength="512" autocomplete="new-password"', 'Leave blank to keep the saved password.', true, 'akd-admin-field--wide'); ?>

                            <?php akd_admin_settings_field('from_name', 'Sender name', 'adminSmtpFromName', $smtpView['from_name'], 'text',
                                'maxlength="100" autocomplete="off"'); ?>
                            <?php akd_admin_settings_field('from_address', 'Sender email', 'adminSmtpFromAddress', $smtpView['from_address'], 'email',
                                'maxlength="254" autocomplete="off" autocapitalize="none" spellcheck="false"'); ?>
                        </div>

                        <div class="akd-admin-form__actions">
                            <button type="submit" class="akd-admin-btn akd-admin-btn--primary" data-smtp-save disabled>Verify and save</button>
                            <button type="button" class="akd-admin-btn" data-smtp-test>Send test email</button>
                            <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-smtp-discard hidden>Discard</button>
                            <button type="button" class="akd-admin-btn akd-admin-btn--ghost akd-admin-btn--danger" data-smtp-reset hidden>Reset to defaults</button>
                            <p class="akd-admin-form__status" data-smtp-dirty aria-live="polite"></p>
                        </div>

                        <p class="akd-admin-field__hint">
                            Test emails go to <?= htmlspecialchars((string) $user['email']) ?>, using the values above, without saving them.
                            Saving checks the connection first, so settings that don't work never replace the ones in use.
                        </p>
                    </form>
                </section>
            <?php endif; ?>

            <?php if ($maintenanceView !== null): ?>
                <section class="akd-admin-section" aria-labelledby="adminMaintenanceTitle"
                    data-maintenance-config='<?= htmlspecialchars(json_encode($maintenanceView, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8') ?>'
                >
                    <div class="akd-admin-section__intro">
                        <h2 class="akd-admin-section__title" id="adminMaintenanceTitle">Maintenance mode</h2>
                        <p class="akd-admin-section__desc">Temporarily closes the member area. The public site, sign up and the admin area stay online, and admins and moderators keep access.</p>
                        <p class="akd-admin-status" data-maintenance-status>
                            <span class="akd-admin-status__dot" aria-hidden="true"></span>
                            <span data-maintenance-status-text></span>
                        </p>
                        <p class="akd-admin-section__desc" data-maintenance-meta></p>
                    </div>

                    <form class="akd-admin-form" id="adminMaintenanceForm" novalidate>
                        <p class="akd-admin-form__alert" role="alert" data-maintenance-error hidden></p>

                        <div class="akd-admin-switch-row">
                            <div>
                                <span class="akd-admin-field__label" id="adminMaintenanceSwitch-label">Maintenance mode</span>
                                <p class="akd-admin-field__hint">When on, members see the maintenance page instead of the member area.</p>
                            </div>
                            <button type="button" class="akd-switch" role="switch" aria-checked="false"
                                aria-labelledby="adminMaintenanceSwitch-label" data-maintenance-switch>
                                <span class="akd-switch__track"><span class="akd-switch__thumb"></span></span>
                            </button>
                        </div>

                        <div class="akd-admin-field" data-field="message">
                            <label class="akd-admin-field__label" for="adminMaintenanceMessage">Message shown to members</label>
                            <textarea id="adminMaintenanceMessage" class="akd-admin-field__input akd-admin-field__input--textarea"
                                rows="4" maxlength="2000" data-maintenance-message
                                aria-describedby="adminMaintenanceMessage-hint adminMaintenanceMessage-error"></textarea>
                            <p class="akd-admin-field__hint" id="adminMaintenanceMessage-hint">
                                Plain text. <span data-maintenance-count></span>
                            </p>
                            <p class="akd-admin-field__error" id="adminMaintenanceMessage-error" data-field-error aria-live="polite"></p>
                        </div>

                        <div class="akd-admin-form__actions">
                            <button type="submit" class="akd-admin-btn akd-admin-btn--primary" data-maintenance-save disabled>Save changes</button>
                            <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-maintenance-discard hidden>Discard</button>
                            <p class="akd-admin-form__status" data-maintenance-dirty aria-live="polite"></p>
                        </div>

                        <p class="akd-admin-field__hint">Every change asks you to verify, and a security notice is emailed to you afterwards.</p>
                    </form>
                </section>
            <?php endif; ?>

            <?php if ($googleView !== null): ?>
                <section class="akd-admin-section" aria-labelledby="adminGoogleTitle"
                    data-google-config='<?= htmlspecialchars(json_encode($googleView, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), ENT_QUOTES, 'UTF-8') ?>'
                >
                    <div class="akd-admin-section__intro">
                        <h2 class="akd-admin-section__title" id="adminGoogleTitle">Google sign-in</h2>
                        <p class="akd-admin-section__desc">The Google OAuth client members use to sign in or sign up with Google.</p>
                        <p class="akd-admin-status" data-google-status hidden>
                            <span class="akd-admin-status__dot" aria-hidden="true"></span>
                            <span data-google-status-text></span>
                        </p>
                        <p class="akd-admin-section__desc" data-google-meta></p>
                    </div>

                    <form class="akd-admin-form" id="adminGoogleForm" novalidate autocomplete="off">
                        <p class="akd-admin-form__alert" role="alert" data-google-error hidden></p>

                        <div class="akd-admin-form__grid">
                            <?php akd_admin_settings_field('client_id', 'Client ID', 'adminGoogleClientId', $googleView['client_id'], 'text',
                                'maxlength="220" autocomplete="off" autocapitalize="none" spellcheck="false" placeholder="1234567890-abc.apps.googleusercontent.com"',
                                '', false, 'akd-admin-field--wide'); ?>

                            <?php akd_admin_settings_field('client_secret', 'Client secret', 'adminGoogleSecret', '', 'password',
                                'maxlength="256" autocomplete="new-password"', 'Leave blank to keep the saved secret.', true, 'akd-admin-field--wide'); ?>

                            <?php akd_admin_settings_field('redirect_uri', 'Redirect URI', 'adminGoogleRedirect', $googleView['redirect_uri'], 'text',
                                'readonly spellcheck="false"',
                                'Add this exact URL under “Authorised redirect URIs” for the client in Google Cloud Console. It comes from the server configuration and can’t be changed here.',
                                false, 'akd-admin-field--wide'); ?>
                        </div>

                        <div class="akd-admin-form__actions">
                            <button type="submit" class="akd-admin-btn akd-admin-btn--primary" data-google-save disabled>Verify and save</button>
                            <button type="button" class="akd-admin-btn" data-google-test>Check with Google</button>
                            <button type="button" class="akd-admin-btn akd-admin-btn--ghost" data-google-discard hidden>Discard</button>
                            <button type="button" class="akd-admin-btn akd-admin-btn--ghost akd-admin-btn--danger" data-google-reset hidden>Reset to defaults</button>
                            <p class="akd-admin-form__status" data-google-dirty aria-live="polite"></p>
                        </div>

                        <p class="akd-admin-field__hint">
                            Saving asks Google to check the credentials first, so ones that don’t work never replace the ones in use.
                            After changing them, do one test sign-in: that is the only way to confirm the redirect URI.
                        </p>
                    </form>
                </section>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</main>

<?php require_once __DIR__ . '/partials/footer.php'; ?>