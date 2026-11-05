<div class="akd-settings-row" data-settings-row="2fa">
    <div class="akd-settings-row__icon akd-settings-row__icon--security" aria-hidden="true">
        <i class="fa-solid fa-shield-halved"></i>
    </div>
    <div class="akd-settings-row__content">
        <div class="akd-settings-row__top">
            <span class="akd-settings-row__label">Two-factor authentication</span>
            <span class="akd-settings-row__status" data-2fa-status data-state="off">
                <span class="akd-settings-row__status-dot" aria-hidden="true"></span>
                <span data-2fa-status-text>Not enabled</span>
            </span>
        </div>
        <p class="akd-settings-row__desc" data-2fa-desc>Add an extra layer of security when signing in.</p>
    </div>
    <button type="button" class="akd-btn akd-btn--secondary akd-settings-row__action" data-2fa-trigger>
        <span data-2fa-action-label>Set up</span>
    </button>
</div>

<div class="akd-settings-row" data-settings-row="sessions">
    <div class="akd-settings-row__icon akd-settings-row__icon--security" aria-hidden="true">
        <i class="fa-solid fa-laptop"></i>
    </div>
    <div class="akd-settings-row__content">
        <div class="akd-settings-row__top">
            <span class="akd-settings-row__label">Active Sessions</span>
        </div>
        <p class="akd-settings-row__desc" data-sessions-desc>
            Review the devices currently signed in to your account.
        </p>
    </div>
    <button type="button" class="akd-btn akd-btn--secondary akd-settings-row__action" data-sessions-trigger>
        <span>Manage</span>
    </button>
</div>