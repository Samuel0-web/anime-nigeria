<?php
$page_title       = "Notifications";
$page_description = "Stay updated with the latest news and updates from the Anime Nigeria community.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Notifications', 'url' => null],
];

// Asks the shared header to run NotificationService::openPage() for this member
// (capture boundary, read first batch, mark that set read) before it renders the badge.
$openNotificationsPage = true;

require_once __DIR__ . '/includes/header.php';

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
    <div class="akd-notifications">
        <div class="akd-notify" data-notify-page
            data-boundary="<?= (int) $notifBoot['boundary'] ?>"
            data-has-more="<?= $notifBoot['has_more'] ? '1' : '0' ?>"
            data-next-cursor="<?= htmlspecialchars((string) ($notifBoot['next_cursor'] ?? '')) ?>"
            data-load-error="<?= $notifLoadError ? '1' : '0' ?>"
        >
            <div class="akd-notify__intro">
                <h2 class="akd-notify__heading">Notifications</h2>
                <p class="akd-notify__subheading">Stay updated with the latest news and updates from the Anime Nigeria community.</p>
            </div>

            <?php require __DIR__ . '/includes/partials/notifications/filter.php'; ?>

            <ul class="akd-notify-group" role="list" data-notify-group<?= empty($notifications) ? ' hidden' : '' ?>>
                <?php foreach ($notifications as $item): ?>
                    <?php require __DIR__ . '/includes/partials/notifications/row.php'; ?>
                <?php endforeach; ?>
            </ul>

            <div class="akd-notify-more" data-notify-more<?= $notifBoot['has_more'] ? '' : ' hidden' ?>>
                <button type="button" class="akd-notify-more__btn" data-notify-load-more>Load more</button>
            </div>

            <p class="akd-notify-loading" data-notify-loading role="status" aria-live="polite" hidden>Loading notifications…</p>

            <div class="akd-notify-error" data-notify-error role="alert"<?= $notifLoadError ? '' : ' hidden' ?>>
                <p class="akd-notify-error__text">We couldn't load your notifications.</p>
                <button type="button" class="akd-notify-more__btn" data-notify-retry>Try again</button>
            </div>

            <?php require __DIR__ . '/includes/partials/notifications/empty.php'; ?>
        </div>

        <div class="akd-notify-bulkbar" data-notify-bulkbar>
            <span class="akd-notify-bulkbar__count" data-notify-bulk-count>0 selected</span>
            <div class="akd-notify-bulkbar__actions">
                <button type="button" class="akd-notify-bulkbar__clear" data-notify-clear-selection>Clear</button>
                <button type="button" class="akd-notify-bulkbar__delete" data-notify-bulk-delete>Delete</button>
            </div>
        </div>
    </div>
</main>