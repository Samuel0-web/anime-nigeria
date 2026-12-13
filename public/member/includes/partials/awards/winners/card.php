<?php
/**
 * The Winners card of one edition: a downloadable image of that edition's published winners (or, once archived,
 * of its frozen snapshot's winners). Expects $cardWinners (null when there is nothing to show) and $cardYear. The
 * image is drawn in the browser by resources/js/member/awards-card.js from the JSON below, when it scrolls into
 * view. Used at the top of the Winners page and once for every archived edition in the history section.
 *
 * @var array<string, mixed>|null $cardWinners
 * @var int|string|null $cardYear
 */

use App\Security\Nonce;

if (empty($cardWinners['items']) || ($cardYear ?? null) === null) {
    return;
}

$cardKey = (int) $cardYear;
?>
<div class="akd-award-cardbox" role="group" aria-labelledby="anaa-<?= $cardKey ?>-card-heading">
    <h3 class="akd-award-cardbox__title" id="anaa-<?= $cardKey ?>-card-heading">ANAA <?= $cardKey ?> winners card</h3>
    <p class="akd-award-cardbox__desc">Save the image or share it from your device.</p>

    <div class="akd-award-card" data-award-card>
        <script type="application/json" data-award-card-data<?= Nonce::attr() ?>><?= json_encode(
            $cardWinners,
            JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
        ) ?></script>

        <div class="akd-award-card__stage">
            <canvas class="akd-award-card__canvas" width="1920" height="1080" data-award-card-canvas role="img"
                aria-label="ANAA <?= $cardKey ?> winners card"
            ></canvas>
            <p class="akd-award-card__status" data-award-card-status hidden></p>
        </div>

        <div class="akd-award-card__actions">
            <button type="button" class="akd-award-btn akd-award-btn--primary akd-award-btn--lg" data-award-card-download>
                <i class="fa-solid fa-download" aria-hidden="true"></i> Download card
            </button>

            <button type="button" class="akd-award-btn akd-award-btn--ghost" data-award-card-share hidden>
                <i class="fa-solid fa-share-nodes" aria-hidden="true"></i> Share
            </button>
        </div>
    </div>
</div>