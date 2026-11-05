<?php
/**
 * Pills come from the central type registry (config/notification_types.php),
 * not from the loaded rows, because filtering is done by the server.
 *
 * @var array $notifications  rows rendered on the page (only used for the Select all button)
 */
$notifyTypes = \App\Services\NotificationService::typesFor('member');
?>
<div class="akd-notify-toolbar">
    <div class="akd-notify-filter" role="group" aria-label="Filter notifications by category" data-notify-filter>
        <div class="akd-notify-filter__row">
            <button type="button" class="akd-notify-filter__nav akd-notify-filter__nav--prev"
                data-filter-nav="prev" aria-label="Show previous categories" hidden
            >
                <i class="fa-solid fa-chevron-left" aria-hidden="true"></i>
            </button>

            <div class="akd-notify-filter__scroll" data-filter-scroll>
                <button type="button" class="akd-notify-filter__pill" data-filter-value="all" aria-pressed="true">
                    All
                </button>
                <?php foreach ($notifyTypes as $typeKey => $type): ?>
                    <button type="button"
                        class="akd-notify-filter__pill<?= $type['accent'] === 'gold' ? ' akd-notify-filter__pill--gold' : '' ?>"
                        data-filter-value="<?= htmlspecialchars($typeKey) ?>"
                        aria-pressed="false"
                    >
                        <?= htmlspecialchars($type['label']) ?>
                    </button>
                <?php endforeach; ?>
            </div>

            <button type="button"
                class="akd-notify-filter__nav akd-notify-filter__nav--next"
                data-filter-nav="next" aria-label="Show more categories" hidden
            >
                <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </div>
    </div>

    <?php // Always rendered; hidden while there is nothing to select. JS toggles it with the list. ?>
    <button type="button" class="akd-notify-selectall" data-notify-select-all aria-pressed="false"<?= empty($notifications) ? ' hidden' : '' ?>>
        <i class="fa-solid fa-check" aria-hidden="true"></i>
        <span data-notify-select-all-label>Select all</span>
    </button>
</div>

<p class="akd-visually-hidden" role="status" aria-live="polite" data-notify-status></p>