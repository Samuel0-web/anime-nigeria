<?php
$page_title       = 'Notifications';
$page_description = 'Updates about the work that needs your attention.';

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Notifications', 'url' => null],
];

// Asks the shared admin header to run NotificationService::openPage() for this account
// (capture boundary, read first batch, mark that set read) before it renders the badge.
$openNotificationsPage = true;

$page_key = 'notifications';
require_once __DIR__ . '/partials/header.php';

// Only the categories this role can receive (a moderator never sees "System").
$notifyRole  = (string) ($user['role'] ?? '');
$notifyTypes = array_filter(
    \App\Services\NotificationService::typesFor('admin'),
    static fn (array $type): bool => in_array($notifyRole, $type['roles'], true)
);

// $notifOpened is set by the header: null means the load failed.
$notifLoadError = $notifOpened === null;
$notifBoot = $notifOpened ?? ['items' => [], 'has_more' => false, 'next_cursor' => null, 'boundary' => 0];

// These rows were just marked read by the header, so they display as read.
// Only notifications that arrive live (SSE) afterwards show as unread.
$notifications = array_map(
    static fn (array $item): array => array_merge($item, ['unread' => false]),
    $notifBoot['items']
);
?>

<main class="akd-content">
    <?php require __DIR__ . '/partials/page-header.php'; ?>

    <div class="akd-anotif" data-notify-page
        data-boundary="<?= (int) $notifBoot['boundary'] ?>"
        data-has-more="<?= $notifBoot['has_more'] ? '1' : '0' ?>"
        data-next-cursor="<?= htmlspecialchars((string) ($notifBoot['next_cursor'] ?? '')) ?>"
        data-load-error="<?= $notifLoadError ? '1' : '0' ?>"
    >
        <div class="akd-anotif-toolbar">
            <div class="akd-anotif-filter" role="group" aria-label="Filter notifications by category" data-notify-filter>
                <button type="button" class="akd-anotif-filter__pill" data-filter-value="all" aria-pressed="true">All</button>
                <?php foreach ($notifyTypes as $typeKey => $type): ?>
                    <button type="button" class="akd-anotif-filter__pill"
                        data-filter-value="<?= htmlspecialchars($typeKey) ?>" aria-pressed="false"
                    >
                        <?= htmlspecialchars($type['label']) ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <label class="akd-anotif-selectall" data-notify-select-all-wrap<?= empty($notifications) ? ' hidden' : '' ?>>
                <span class="akd-ann-check">
                    <input type="checkbox" data-notify-select-all aria-label="Select all notifications shown">
                    <span class="akd-ann-check__box" aria-hidden="true">
                        <i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i>
                    </span>
                </span>
                <span>Select all</span>
            </label>
        </div>

        <p class="visually-hidden" role="status" aria-live="polite" data-notify-status></p>

        <ul class="akd-anotif-list" role="list" data-notify-group<?= empty($notifications) ? ' hidden' : '' ?>>
            <?php foreach ($notifications as $item): ?>
                <?php require __DIR__ . '/partials/notifications/row.php'; ?>
            <?php endforeach; ?>
        </ul>

        <div class="akd-ann-skeleton" data-notify-loading aria-hidden="true" hidden>
            <?php for ($i = 0; $i < 3; $i++): ?>
                <div class="akd-ann-skeleton__row">
                    <span class="akd-ann-skeleton__thumb"></span>
                    <span class="akd-ann-skeleton__lines"><span></span><span></span></span>
                </div>
            <?php endfor; ?>
        </div>

        <div class="akd-ann-more" data-notify-more<?= $notifBoot['has_more'] ? '' : ' hidden' ?>>
            <button type="button" class="akd-admin-btn" data-notify-load-more>Load more</button>
        </div>

        <div class="akd-ann-state" data-notify-empty<?= (empty($notifications) && !$notifLoadError) ? '' : ' hidden' ?>>
            <span class="akd-ann-state__icon" aria-hidden="true"><i class="fa-solid fa-bell"></i></span>
            <h3 class="akd-ann-state__title">No notifications yet</h3>
            <p class="akd-ann-state__text">Updates that need your attention will appear here.</p>
        </div>

        <div class="akd-ann-state akd-ann-state--error" data-notify-error role="alert"<?= $notifLoadError ? '' : ' hidden' ?>>
            <span class="akd-ann-state__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
            <h3 class="akd-ann-state__title">Couldn't load notifications</h3>
            <p class="akd-ann-state__text">Check your connection and try again.</p>
            <button type="button" class="akd-admin-btn" data-notify-retry>
                <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Try again
            </button>
        </div>

        <div class="akd-ann-bulkbar" data-notify-bulkbar role="region" aria-label="Bulk actions for notifications">
            <span class="akd-ann-bulkbar__count" data-notify-bulk-count aria-live="polite">0 selected</span>
            <div class="akd-ann-bulkbar__actions">
                <button type="button" class="akd-ann-bulkbar__clear" data-notify-clear-selection>Clear</button>
                <button type="button" class="akd-ann-bulkbar__delete" data-notify-bulk-delete>Delete</button>
            </div>
        </div>
    </div>
</main>

<?php require_once __DIR__ . '/partials/footer.php'; ?>