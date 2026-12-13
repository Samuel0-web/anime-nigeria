<?php
$awards = require __DIR__ . '/../includes/data/awards-view.php';
$awardsYear = $awards['edition']['year'] ?? null;

$page_title       = "ANAA Winners";
$page_description = "The winners of the Anime Nigeria Anime Awards.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Awards', 'url' => '/member/awards/overview'],
    ['label' => 'Winners', 'url' => null],
];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/data/awards-support.php';

$winnersPage = $awards['copy']['winners'];

// Categories with a published winner. One is featured; the rest go in the grid.
$winnerCategories = array_values(array_filter(
    $awards['categories'],
    static fn (array $category): bool => $category['winner'] !== null
));
$featured = null;

foreach ($winnerCategories as $category) {
    if (!empty($category['featured'])) {
        $featured = $category;
        break;
    }
}

$featured ??= $winnerCategories[0] ?? null;
$others = array_values(array_filter(
    $winnerCategories,
    static fn (array $category): bool => $featured === null || $category['slug'] !== $featured['slug']
));

// With no edition running, the page is the newest archived edition (featured winner, winners grid and every
// nominee list), and older editions follow below it. While an edition is running, the page is unchanged and
// archived editions only appear in the history section.
$archiveTop = null;

if (($awards['state'] ?? '') === 'none' && $awards['history'] !== []) {
    $archiveTop = array_shift($awards['history']);
    $archiveView = akd_award_archive_view($archiveTop);
    $featured = $archiveView['featured'];
    $others = $archiveView['others'];
    $awards['edition'] = ['year' => $archiveTop['year'], 'hero' => $archiveTop['hero']];
    $awards['phase'] = 'winners';
    $winnersPage = [
        'active' => true,
        'statusLabel' => 'Archived',
        'description' => 'The winners of ANAA {year}, chosen by the community.',
        'ctaLabel' => 'ANAA Overview',
        'ctaLink' => '/member/awards/overview',
    ];
}

// The Winners card: only published winners (or, once archived, the frozen snapshot's winners). Nothing is drawn
// for what does not exist. The member's own vote card lives on the voting page, never here.
$cardLogo = '/uploads/logos/Group-2.png';
$cardWinners = null;
$cardYear = $awards['edition']['year'] ?? null;

if (!empty($winnersPage['active']) && $cardYear !== null) {
    $winnerItems = [];

    if ($archiveTop !== null) {
        foreach ($archiveTop['winners'] as $item) {
            $winnerItems[] = ['category' => $item['category'], 'title' => $item['title'],
                'subtitle' => $item['subtitle'], 'image' => $item['image']];
        }
    } else {
        foreach ($winnerCategories as $category) {
            $winnerItems[] = ['category' => $category['name'], 'title' => $category['winner']['title'],
                'subtitle' => $category['winner']['subtitle'], 'image' => $category['winner']['image']];
        }
    }

    if ($winnerItems !== []) {
        $cardWinners = ['mode' => 'winners', 'year' => $cardYear, 'logo' => $cardLogo, 'items' => $winnerItems];
    }
}
?>

<main class="akd-content">
    <div class="akd-anaa akd-award-container">
        <?php require __DIR__ . '/../includes/partials/awards/winners/hero.php'; ?>

        <?php if (!empty($winnersPage['active'])): ?>
            <?php require __DIR__ . '/../includes/partials/awards/winners/featured.php'; ?>
            <?php require __DIR__ . '/../includes/partials/awards/winners/grid.php'; ?>
            <?php require __DIR__ . '/../includes/partials/awards/winners/card.php'; ?>
            <?php if ($archiveTop !== null): ?>
                <?php $archiveEdition = $archiveTop; ?>
                <?php require __DIR__ . '/../includes/partials/awards/winners/archive-nominees.php'; ?>
            <?php endif; ?>
        <?php else: ?>
            <?php require __DIR__ . '/../includes/partials/awards/winners/notice.php'; ?>
        <?php endif; ?>

        <?php require __DIR__ . '/../includes/partials/awards/winners/celebration.php'; ?>
        <?php require __DIR__ . '/../includes/partials/awards/winners/previous.php'; ?>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>