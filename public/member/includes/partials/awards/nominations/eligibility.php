<?php
/**
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view. Only the entry types this
 * edition has are listed. Not shown without an edition or rules.
 */

$edition = $awards['edition'];
$rules   = $awards['rules'];

if ($edition === null || $rules === []) {
    return;
}

$start  = $edition['eligibility']['start'];
$end    = $edition['eligibility']['end'];
$period = ($start && $end) ? ' from ' . akd_award_format_date($start) . ' to ' . akd_award_format_date($end) : '';
?>
<section class="akd-award-section akd-award-eligibility" aria-labelledby="anaa-eligibility-heading">
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">Before You Nominate</p>
            <h2 class="akd-award-section__title" id="anaa-eligibility-heading">Eligibility</h2>
            <p class="akd-award-section__desc">
                ANAA <?= htmlspecialchars((string) $edition['year']) ?> covers anime, characters and moments<?= htmlspecialchars($period) ?>.
            </p>
        </div>
    </header>

    <div class="akd-award-eligibility__grid">
        <?php foreach ($rules as $group): ?>
            <div class="akd-award-eligibility__card">
                <h3 class="akd-award-eligibility__label"><?= htmlspecialchars($group['label']) ?></h3>
                <ul class="akd-award-eligibility__list">
                    <?php foreach ($group['items'] as $item): ?>
                        <li><?= htmlspecialchars($item) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    </div>
</section>