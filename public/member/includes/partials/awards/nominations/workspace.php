<?php
/**
 * The interactive nomination workspace. All interactivity runs in resources/js/member/awards-nominations.js, which
 * is handed the published shortlist and this member's own nominations for today, and sends nominations to
 * /member/api/awards/nominations. The server decides every rule.
 *
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view.
 */

$categories = array_values(array_filter(
    $awards['categories'],
    static fn (array $category): bool => $category['entries'] !== []
));

if ($categories === []) {
    return;
}

$window = $awards['window'] ?? [];

$workspaceData = [
    'endpoint'        => '/member/api/awards/nominations',
    'categories'      => array_map(static fn (array $c): array => [
        'slug' => $c['slug'], 'name' => $c['name'], 'accent' => $c['accent'],
    ], $categories),
    'categoryEntries' => array_combine(array_column($categories, 'slug'), array_column($categories, 'entries')),
    'nominatedToday'  => (object) $awards['viewer']['nominatedToday'],
    'window'          => [
        'accepting'   => (bool) ($window['accepting'] ?? false),
        'nextOpensAt' => $window['nextOpensAt'] ?? null,
    ],
];
?>
<section class="akd-award-section akd-nomination-workspace" aria-labelledby="anaa-workspace-heading" data-nomination-workspace>
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">Your Nomination</p>
            <h2 class="akd-award-section__title" id="anaa-workspace-heading">Choose a category</h2>
            <p class="akd-award-section__desc">Your nominations help shape the awards. Pick a category, search for an eligible entry, and submit. You can nominate once per category each day.</p>
        </div>
    </header>

    <script type="application/json" data-nomination-data><?= json_encode(
        $workspaceData,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?></script>

    <div class="akd-nomination-grid">
        <nav class="akd-nomination-categories" aria-label="Nomination categories">
            <ul class="akd-nomination-categories__list" data-nomination-category-list></ul>
        </nav>

        <div class="akd-nomination-panel">
            <div class="akd-nomination-panel__search">
                <label class="akd-nomination-panel__search-label" for="anaa-nomination-search">Search eligible entries</label>
                <div class="akd-nomination-panel__search-field">
                    <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                    <input
                        type="text"
                        id="anaa-nomination-search"
                        class="akd-nomination-panel__search-input"
                        placeholder="Search by title..."
                        autocomplete="off"
                        data-nomination-search
                    >
                </div>
            </div>

            <ul class="akd-nomination-results" data-nomination-results></ul>

            <div class="akd-nomination-review" data-nomination-review hidden></div>
        </div>
    </div>

    <div class="akd-nomination-submitted" data-nomination-submitted hidden>
        <h3 class="akd-nomination-submitted__title">Your nominations today</h3>
        <ul class="akd-nomination-submitted__list" data-nomination-submitted-list></ul>
    </div>
</section>