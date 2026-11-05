<?php
$prefCopy = [
    'notifications_enabled' => [
        'on'  => 'Optional in-app notifications are on. Security alerts are always delivered.',
        'off' => 'Optional in-app notifications are off. Security alerts are still delivered.',
    ],
    'optional_emails_enabled' => [
        'on'  => 'Optional emails are on. Account and security emails are always sent.',
        'off' => 'Optional emails are off. Account and security emails are still sent.',
    ],
];
$prefRows = [
    ['key' => 'notifications_enabled', 'row' => 'notifications', 'icon' => 'fa-bell', 'label' => 'In-app notifications'],
    ['key' => 'optional_emails_enabled', 'row' => 'email', 'icon' => 'fa-envelope', 'label' => 'Optional emails'],
];
?>
<?php foreach ($prefRows as $prefRow): ?>
    <?php
    $prefOn = !empty($settingsPrefs[$prefRow['key']]);
    $prefCopyRow = $prefCopy[$prefRow['key']];
    $prefLabelId = 'settingsPref-' . $prefRow['row'] . '-label';
    ?>
    <div class="akd-settings-row" data-settings-row="<?= htmlspecialchars($prefRow['row']) ?>">
        <div class="akd-settings-row__icon" aria-hidden="true">
            <i class="fa-solid <?= htmlspecialchars($prefRow['icon']) ?>"></i>
        </div>
        <div class="akd-settings-row__content">
            <span class="akd-settings-row__label" id="<?= htmlspecialchars($prefLabelId) ?>"><?= htmlspecialchars($prefRow['label']) ?></span>
            <p class="akd-settings-row__desc" data-pref-desc
                data-on="<?= htmlspecialchars($prefCopyRow['on']) ?>"
                data-off="<?= htmlspecialchars($prefCopyRow['off']) ?>"
            ><?= htmlspecialchars($prefOn ? $prefCopyRow['on'] : $prefCopyRow['off']) ?></p>
        </div>
        <button type="button" class="akd-switch" role="switch"
            aria-checked="<?= $prefOn ? 'true' : 'false' ?>"
            aria-labelledby="<?= htmlspecialchars($prefLabelId) ?>"
            data-pref-switch="<?= htmlspecialchars($prefRow['key']) ?>"
        >
            <span class="akd-switch__track"><span class="akd-switch__thumb"></span></span>
        </button>
    </div>
<?php endforeach; ?>