<?php
use App\Core\Logger;
use App\Security\Nonce;
use App\Services\HelpAdminService;

// Admin only. header.php lets moderators in, so check here, before it starts sending HTML.
require_once __DIR__ . '/../../bootstrap.php';

global $auth;
$auth->requireAuth();

if (($auth->user()['role'] ?? '') !== 'admin') {
    header('Location: /home');
    exit;
}
$page_title       = 'Help Centre';
$page_description = 'Write and publish help articles, and manage categories.';

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Help Centre', 'url' => null],
];

$page_key = 'help';

require_once __DIR__ . '/partials/header.php';

$helpBoot = [
    'pageSize'   => HelpAdminService::PAGE_SIZE,
    'icons'      => HelpAdminService::ICONS,
    'loadError'  => false,
    'articles'   => ['items' => [], 'has_more' => false, 'counts' => ['draft' => 0, 'published' => 0]],
    'categories' => [],
];

try {
    $helpAdmin = HelpAdminService::make();
    $list = $helpAdmin->listArticles([]);
    $helpBoot['articles'] = ['items' => $list['items'], 'has_more' => $list['has_more'], 'counts' => $list['counts']];
    $helpBoot['categories'] = $helpAdmin->listCategories()['items'];
} catch (\Throwable $e) {
    Logger::error($e);
    $helpBoot['loadError'] = true;
}

if (!function_exists('akd_admin_help_list')) {
    /** Static shell for one list. The JS owns rows, counts, selection, empty and error copy. */
    function akd_admin_help_list(string $noun, array $headLabels, bool $paged): void {
        ?>
        <div class="akd-bl-listwrap">
            <div class="akd-bl-head" data-list-head hidden>
                <label class="akd-ann-check">
                    <input type="checkbox" data-select-all aria-label="Select all <?= $noun ?> shown">
                    <span class="akd-ann-check__box" aria-hidden="true">
                        <i class="fa-solid fa-check"></i><i class="fa-solid fa-minus"></i>
                    </span>
                </label>
                <span class="akd-bl-head__title">
                    <span class="akd-bl-head__narrow">Select all</span>
                    <span class="akd-bl-head__wide"><?= htmlspecialchars($headLabels[0]) ?></span>
                </span>
                <?php foreach (array_slice($headLabels, 1) as $label): ?>
                    <span class="akd-bl-head__col"><?= htmlspecialchars($label) ?></span>
                <?php endforeach; ?>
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
                <h3 class="akd-ann-state__title">Couldn't load <?= $noun ?></h3>
                <p class="akd-ann-state__text">Check your connection and try again.</p>
                <button type="button" class="akd-admin-btn" data-action="retry">
                    <i class="fa-solid fa-rotate-right" aria-hidden="true"></i> Try again
                </button>
            </div>

            <?php if ($paged): ?>
                <div class="akd-ann-more" data-more hidden>
                    <button type="button" class="akd-admin-btn" data-action="load-more">Show more</button>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }
}
?>

<main class="akd-content">
    <?php require __DIR__ . '/partials/page-header.php'; ?>

    <div class="akd-bl" id="akdHelp">
        <div class="akd-bl__tabs" role="tablist" aria-label="Help Centre management" data-no-sidebar-swipe>
            <?php foreach (['articles' => 'Articles', 'categories' => 'Categories'] as $kind => $label): ?>
                <button type="button" class="akd-bl__tab" role="tab" id="hcTab-<?= $kind ?>"
                    aria-controls="hcPanel-<?= $kind ?>" aria-selected="<?= $kind === 'articles' ? 'true' : 'false' ?>"
                    <?= $kind === 'articles' ? '' : 'tabindex="-1"' ?> data-hc-tab="<?= $kind ?>"
                >
                    <?= $label ?>
                    <span class="akd-bl__tab-count" data-tab-count="<?= $kind ?>">0</span>
                </button>
            <?php endforeach; ?>
        </div>

        <!-- Articles -->
        <section class="akd-bl-panel" id="hcPanel-articles" role="tabpanel" aria-labelledby="hcTab-articles" data-hc-panel="articles">
            <div class="akd-bl-toolbar">
                <div class="akd-bl-search">
                    <i class="fa-solid fa-magnifying-glass akd-bl-search__icon" aria-hidden="true"></i>
                    <input type="text" inputmode="search" enterkeyhint="search" role="searchbox"
                        class="akd-admin-field__input akd-bl-search__input" data-search
                        placeholder="Search title, slug or description" aria-label="Search articles"
                        autocomplete="off" maxlength="100">
                    <button type="button" class="akd-bl-search__clear" data-search-clear aria-label="Clear search" hidden>
                        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
                    </button>
                </div>

                <div class="akd-select akd-bl-select" data-filter-category>
                    <button type="button" class="akd-admin-field__input akd-select__trigger"
                        aria-haspopup="listbox" aria-expanded="false" aria-label="Filter by category">
                        <span class="akd-select__label" data-select-label>All categories</span>
                        <i class="fa-solid fa-chevron-down akd-select__chevron" aria-hidden="true"></i>
                    </button>
                </div>

                <button type="button" class="akd-admin-btn akd-admin-btn--primary akd-bl-toolbar__create" data-action="create">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> New article
                </button>
            </div>

            <div class="akd-bl-chips" role="group" aria-label="Filter by status">
                <?php foreach (['all' => 'All', 'draft' => 'Drafts', 'published' => 'Published'] as $key => $label): ?>
                    <button type="button" class="akd-bl-chip" data-status-filter="<?= $key ?>"
                        aria-pressed="<?= $key === 'all' ? 'true' : 'false' ?>">
                        <?= $label ?> <span class="akd-bl-chip__count" data-status-count="<?= $key ?>">0</span>
                    </button>
                <?php endforeach; ?>
            </div>

            <p class="akd-bl-summary" data-summary aria-live="polite"></p>
            <?php akd_admin_help_list('articles', ['Article', 'Status', 'Date', 'Category'], true); ?>
        </section>

        <!-- Categories -->
        <section class="akd-bl-panel" id="hcPanel-categories" role="tabpanel" aria-labelledby="hcTab-categories"
            data-hc-panel="categories" hidden>
            <div class="akd-bl-toolbar">
                <p class="akd-bl-summary" data-summary aria-live="polite"></p>
                <button type="button" class="akd-admin-btn akd-admin-btn--primary akd-bl-toolbar__create" data-action="create">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> New category
                </button>
            </div>
            <?php akd_admin_help_list('categories', ['Category', 'Description', 'Articles'], false); ?>
        </section>
    </div>

    <?php foreach (['articles', 'categories'] as $barKind): ?>
        <div class="akd-ann-bulkbar" data-bulkbar="<?= $barKind ?>" role="region" aria-label="Bulk actions">
            <span class="akd-ann-bulkbar__count" data-bulk-count aria-live="polite">0 selected</span>
            <div class="akd-ann-bulkbar__actions">
                <button type="button" class="akd-ann-bulkbar__clear" data-bulk-action="clear">Clear</button>
                <button type="button" class="akd-ann-bulkbar__delete" data-bulk-action="delete">Delete</button>
            </div>
        </div>
    <?php endforeach; ?>

<script type="application/json" id="akdHelpData"<?= Nonce::attr() ?>>
    <?= json_encode(
        $helpBoot,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?>
</script>
</main>

<?php require_once __DIR__ . '/partials/footer.php'; ?>