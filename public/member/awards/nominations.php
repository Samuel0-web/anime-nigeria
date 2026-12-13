<?php
$awards = require __DIR__ . '/../includes/data/awards-view.php';
$awardsYear = $awards['edition']['year'] ?? null;

$page_title       = "ANAA Nominations";
$page_description = $awardsYear !== null
    ? "Nominate your favourites for ANAA {$awardsYear}."
    : "Nominations for the Anime Nigeria Anime Awards.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Awards', 'url' => '/member/awards/overview'],
    ['label' => 'Nominations', 'url' => null],
];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/data/awards-support.php';

$showEligibility = in_array($awards['state'], ['coming_soon', 'nominations_scheduled', 'nominations_open'], true);
?>

<main class="akd-content">
    <div class="akd-anaa akd-award-container">
        <?php require __DIR__ . '/../includes/partials/awards/nominations/status.php'; ?>
        <?php if ($showEligibility): ?>
            <?php require __DIR__ . '/../includes/partials/awards/nominations/eligibility.php'; ?>
        <?php endif; ?>
        <?php if (!empty($awards['copy']['nominations']['active'])): ?>
            <?php require __DIR__ . '/../includes/partials/awards/nominations/workspace.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/../includes/partials/awards/nominations/categories-preview.php'; ?>
        <?php endif; ?>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>