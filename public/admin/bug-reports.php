<?php
use App\Core\Logger;
use App\Security\Nonce;
use App\Services\BugReportAdminService;

// Admin only. header.php lets moderators in, so check here, before it starts sending HTML.
require_once __DIR__ . '/../../bootstrap.php';

global $auth;
$auth->requireAuth();

if (($auth->user()['role'] ?? '') !== 'admin') {
    header('Location: /home');
    exit;
}

$page_title       = 'Bug Reports';
$page_description = 'Review, triage and close the bug reports members send.';

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Bug Reports', 'url' => null],
];

$page_key = 'bug-reports';

require_once __DIR__ . '/partials/header.php';

$openId = filter_var($_GET['report'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

$bugBoot = [
    'openId'    => $openId === false ? null : $openId,
    'loadError' => false,
    'items'     => [],
    'has_more'  => false,
    'counts'    => ['new' => 0, 'investigating' => 0, 'resolved' => 0, 'closed' => 0],
];

try {
    $list = BugReportAdminService::make()->list([]);
    $bugBoot['items'] = $list['items'];
    $bugBoot['has_more'] = $list['has_more'];
    $bugBoot['counts'] = $list['counts'];
} catch (\Throwable $e) {
    Logger::error($e);
    $bugBoot['loadError'] = true;
}
?>

<main class="akd-content">
    <?php require __DIR__ . '/partials/page-header.php'; ?>

    <div class="akd-bl" id="akdBugs">
        <section class="akd-bl-panel" aria-label="Bug reports">
            <div class="akd-bl-toolbar">
                <div class="akd-bl-search">
                    <i class="fa-solid fa-magnifying-glass akd-bl-search__icon" aria-hidden="true"></i>
                    <input type="text" inputmode="search" enterkeyhint="search" role="searchbox"
                        class="akd-admin-field__input akd-bl-search__input" data-search
                        placeholder="Search description, username, page or #id" aria-label="Search bug reports"
                        autocomplete="off" maxlength="100">
                    <button type="button" class="akd-bl-search__clear" data-search-clear aria-label="Clear search" hidden>
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </div>
            </div>

            <div class="akd-bl-chips" role="group" aria-label="Filter by status">
                <?php foreach (['all' => 'All', 'new' => 'New', 'investigating' => 'Investigating', 'resolved' => 'Resolved', 'closed' => 'Closed'] as $key => $label): ?>
                    <button type="button" class="akd-bl-chip" data-status-filter="<?= $key ?>"
                        aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>">
                        <?= $label ?> <span class="akd-bl-chip__count" data-status-count="<?= $key ?>">0</span>
                    </button>
                <?php endforeach; ?>
            </div>

            <p class="akd-bl-summary" data-summary aria-live="polite"></p>

            <div class="akd-bl-listwrap">
                <div class="akd-bl-head" data-list-head hidden>
                    <label class="akd-ann-check">
                        <input type="checkbox" data-select-all aria-label="Select all reports shown">
                        <span class="akd-ann-check__box" aria-hidden="true">
                            <i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i>
                        </span>
                    </label>
                    <span class="akd-bl-head__title">
                        <span class="akd-bl-head__narrow">Select all</span>
                        <span class="akd-bl-head__wide">Report</span>
                    </span>
                    <span class="akd-bl-head__col">Status</span>
                    <span class="akd-bl-head__col">Date</span>
                    <span class="akd-bl-head__col">Images</span>
                    <span class="akd-bl-head__col" aria-hidden="true"></span>
                </div>

                <ul class="akd-bl-list" role="list" data-list></ul>

                <div class="akd-ann-skeleton" data-skeleton aria-hidden="true">
                    <?php for ($i = 0; $i < 3; $i++): ?>
                        <div class="akd-ann-skeleton__row">
                            <span class="akd-ann-skeleton__thumb"></span>
                            <span class="akd-ann-skeleton__lines"><span></span><span></span></span>
                        </div>
                    <?php endfor; ?>
                </div>

                <div class="akd-ann-state" data-empty hidden>
                    <span class="akd-ann-state__icon" aria-hidden="true"><i class="fa-solid" data-empty-icon></i></span>
                    <h3 class="akd-ann-state__title" data-empty-title></h3>
                    <p class="akd-ann-state__text" data-empty-text></p>
                    <button type="button" class="akd-admin-btn akd-admin-btn--primary" data-empty-action></button>
                </div>

                <div class="akd-ann-state akd-ann-state--error" data-error role="alert" hidden>
                    <span class="akd-ann-state__icon" aria-hidden="true"><i class="fa-solid fa-circle-exclamation"></i></span>
                    <h3 class="akd-ann-state__title">Couldn't load reports</h3>
                    <p class="akd-ann-state__text">Check your connection and try again.</p>
                    <button type="button" class="akd-admin-btn" data-action="retry">
                        <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Try again
                    </button>
                </div>

                <div class="akd-ann-more" data-more hidden>
                    <button type="button" class="akd-admin-btn" data-action="load-more">Show more</button>
                </div>
            </div>
        </section>
    </div>

    <div class="akd-ann-bulkbar" data-bulkbar="reports" role="region" aria-label="Bulk actions">
        <span class="akd-ann-bulkbar__count" data-bulk-count aria-live="polite">0 selected</span>
        <div class="akd-ann-bulkbar__actions">
            <button type="button" class="akd-ann-bulkbar__clear" data-bulk-action="clear">Clear</button>
            <button type="button" class="akd-ann-bulkbar__delete" data-bulk-action="delete">Delete</button>
        </div>
    </div>

<script type="application/json" id="akdBugsData"<?= Nonce::attr() ?>>
    <?= json_encode(
        $bugBoot,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?>
</script>
</main>

<?php require_once __DIR__ . '/partials/footer.php'; ?>