<?php
/**
 * Live runoffs for the signed-in member: one card per tied category with only the tied nominees. The cards are
 * rendered by resources/js/member/awards-voting.js from the JSON below and send votes to
 * /member/api/awards/runoffs. Not shown when there is no runoff to show.
 *
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view.
 */
use App\Security\Nonce;

/** @var array<string, mixed> $awards */

$runoffs = array_values(array_filter(
    $awards['viewer']['runoffs'],
    static fn (array $runoff): bool => $runoff['period'] !== 'closed'
));

if ($runoffs === []) {
    return;
}

$runoffData = ['endpoint' => '/member/api/awards/runoffs', 'runoffs' => $runoffs];
?>
<section class="akd-award-section akd-runoff" aria-labelledby="anaa-runoff-heading" data-runoff-app>
    <header class="akd-award-section__header">
        <div class="akd-award-section__heading-group">
            <p class="akd-award-section__eyebrow">Runoff</p>
            <h2 class="akd-award-section__title" id="anaa-runoff-heading">Tie-break runoffs</h2>
            <p class="akd-award-section__desc">These categories ended in a tie. One more round decides each of them, with only the tied nominees on the ballot.</p>
        </div>
    </header>

    <script type="application/json" data-runoff-data<?= Nonce::attr() ?>><?= json_encode(
        $runoffData,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?></script>

    <div class="akd-runoff__list" data-runoff-list></div>
</section>