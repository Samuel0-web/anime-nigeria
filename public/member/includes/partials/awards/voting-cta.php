<?php
/** @var array<string, mixed> $awards */
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view. Not shown when the
 * current state has no call to action.
 */

$cta  = $awards['copy']['cta'];
$year = $awards['edition']['year'] ?? null;

if ($cta === null) {
    return;
}

[$heading, $description, $label, $link] = $cta;
?>
<section class="akd-award-cta" aria-labelledby="anaa-cta-heading">
    <div class="akd-award-cta__grain" aria-hidden="true"></div>
    <div class="akd-award-cta__content">
        <h2 class="akd-award-cta__heading" id="anaa-cta-heading"><?= htmlspecialchars(akd_award_text($heading, $year)) ?></h2>
        <p class="akd-award-cta__desc"><?= htmlspecialchars(akd_award_text($description, $year)) ?></p>
        <a href="<?= htmlspecialchars($link) ?>" class="akd-award-btn akd-award-btn--primary akd-award-btn--lg">
            <?= htmlspecialchars($label) ?>
        </a>
    </div>
</section>