<?php
$page_title       = "Settings";
$page_description = "Manage your account settings and preferences.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Settings', 'url' => null],
];

require_once __DIR__ . '/includes/header.php';

$settingsPrefs = \App\Services\PreferencesService::make()->forUser((int) $user['id']);
?>

<main class="akd-content">
    <div class="akd-settings" data-settings-endpoint="/member/api/settings">
        <!-- Security -->
        <section class="akd-settings__section" aria-labelledby="settings-security-heading">
            <h2 class="akd-settings__section-title" id="settings-security-heading">Security</h2>
            <div class="akd-settings-group">
                <?php require __DIR__ . '/../../includes/settings/security-rows.php'; ?>
            </div>
        </section>

        <!-- Notifications & Email -->
        <section class="akd-settings__section" aria-labelledby="settings-notifications-heading">
            <h2 class="akd-settings__section-title" id="settings-notifications-heading">Notifications &amp; Email</h2>
            <div class="akd-settings-group">
                <?php require __DIR__ . '/../../includes/settings/notification-rows.php'; ?>
            </div>
        </section>

        <!-- Preferences -->
        <section class="akd-settings__section" aria-labelledby="settings-preferences-heading">
            <h2 class="akd-settings__section-title" id="settings-preferences-heading">Preferences</h2>
            <div class="akd-settings-group">
                <div class="akd-settings-row" data-settings-row="accent">
                    <div class="akd-settings-row__icon akd-settings-row__icon--accent" aria-hidden="true"><i class="fa-solid fa-palette"></i></div>
                    <div class="akd-settings-row__content">
                        <div class="akd-settings-row__top">
                            <span class="akd-settings-row__label">Accent</span>
                            <span class="akd-settings-row__value" data-accent-status><?= htmlspecialchars((string) $settingsPrefs['accent_label']) ?></span>
                        </div>
                        <p class="akd-settings-row__desc">Personalize selected controls, highlights, and focus states on every device you use.</p>
                    </div>
                    <button type="button" class="akd-btn akd-btn--secondary akd-settings-row__action" data-accent-trigger>Choose</button>
                </div>

                <?php require __DIR__ . '/../../includes/settings/timezone-row.php'; ?>
            </div>
        </section>

        <!-- Account & Data -->
        <section class="akd-settings__section" aria-labelledby="settings-data-heading">
            <h2 class="akd-settings__section-title" id="settings-data-heading">Account &amp; Data</h2>
            <div class="akd-settings-group">
                <div class="akd-settings-row" data-settings-row="download">
                    <div class="akd-settings-row__icon" aria-hidden="true"><i class="fa-solid fa-cloud-arrow-down"></i></div>
                    <div class="akd-settings-row__content">
                        <span class="akd-settings-row__label">Download my data</span>
                        <p class="akd-settings-row__desc" data-download-desc>Get a copy of your profile, achievements, and activity.</p>
                    </div>

                    <button type="button" class="akd-btn akd-btn--secondary akd-settings-row__action" data-download-trigger>
                        <span data-download-label>Download</span>
                    </button>
                </div>
            </div>
        </section>

        <!-- Danger Zone -->
        <section class="akd-settings__section akd-settings__section--danger" aria-labelledby="settings-danger-heading">
            <h2 class="akd-settings__section-title akd-settings__section-title--danger" id="settings-danger-heading">Danger Zone</h2>
            <div class="akd-settings-group akd-settings-group--danger">
                <div class="akd-settings-row" data-settings-row="delete">
                    <div class="akd-settings-row__icon akd-settings-row__icon--danger" aria-hidden="true">
                        <i class="fa-solid fa-triangle-exclamation"></i>
                    </div>
                    <div class="akd-settings-row__content">
                        <span class="akd-settings-row__label">Delete account</span>
                        <p class="akd-settings-row__desc">Permanently remove your account and all associated data. This can't be undone.</p>
                    </div>
                    <button type="button" class="akd-btn akd-btn--danger akd-settings-row__action" data-delete-trigger>Delete account</button>
                </div>
            </div>
        </section>
    </div>
</main>

<?php require_once __DIR__ . '/includes/footer.php'; ?>