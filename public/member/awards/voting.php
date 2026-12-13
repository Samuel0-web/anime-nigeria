<?php
$awards = require __DIR__ . '/../includes/data/awards-view.php';
$awardsYear = $awards['edition']['year'] ?? null;

$page_title       = "ANAA Voting";
$page_description = $awardsYear !== null
    ? "Cast your vote for ANAA {$awardsYear}."
    : "Voting for the Anime Nigeria Anime Awards.";

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/dashboard'],
    ['label' => 'Awards', 'url' => '/member/awards/overview'],
    ['label' => 'Voting', 'url' => null],
];

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/data/awards-support.php';

$votingPage = $awards['copy']['voting'];
$ballotOpen = !empty($votingPage['active']);
?>

<main class="akd-content">
    <div class="akd-anaa akd-award-container<?= $ballotOpen ? ' akd-award-container--voting' : '' ?>">
        <?php require __DIR__ . '/../includes/partials/awards/voting/runoffs.php'; ?>

        <?php if ($ballotOpen): ?>
            <?php require __DIR__ . '/../includes/partials/awards/voting/experience.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/../includes/partials/awards/voting/closed.php'; ?>
        <?php endif; ?>
    </div>
</main>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>