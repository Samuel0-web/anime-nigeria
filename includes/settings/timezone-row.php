<?php
$prefTimezone = (string) $settingsPrefs['timezone'];
$prefTimezoneOffset = (string) $settingsPrefs['timezone_offset'];
?>
<div class="akd-settings-row" data-settings-row="timezone"
    data-timezone="<?= htmlspecialchars($prefTimezone) ?>"
    data-timezone-offset="<?= htmlspecialchars($prefTimezoneOffset) ?>"
>
    <div class="akd-settings-row__icon" aria-hidden="true"><i class="fa-solid fa-globe"></i></div>
    <div class="akd-settings-row__content">
        <div class="akd-settings-row__top">
            <span class="akd-settings-row__label">Time zone</span>
            <span class="akd-settings-row__value" data-timezone-status-text><?= htmlspecialchars(str_replace('_', ' ', $prefTimezone) . ' (' . $prefTimezoneOffset . ')') ?></span>
        </div>
        <p class="akd-settings-row__desc">Used for event times, reminders, and other scheduled activities.</p>
    </div>
    <button type="button" class="akd-btn akd-btn--secondary akd-settings-row__action" data-timezone-trigger>Change</button>
</div>