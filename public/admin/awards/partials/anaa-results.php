<?php
// public/admin/awards/partials/anaa-results.php
// Expects $resultsBootstrap from public/admin/awards/anaa.php. The Nominations panel is rendered by
// resources/js/admin/anaa-nominations.js. Voting and Results arrive in the next step.

use App\Security\Nonce;

$tabs = ['nominations' => 'Nominations', 'voting' => 'Voting', 'results' => 'Results'];
$soon = [];
?>
<div class="akd-aw-setup" id="akdAnaaResults">
    <div class="akd-aw-tabs" role="tablist" aria-label="Review and results sections">
        <?php foreach ($tabs as $key => $label): ?>
            <button type="button" class="akd-aw-tabs__tab" role="tab" id="awTab-<?= $key ?>"
                aria-controls="awPanel-<?= $key ?>" aria-selected="<?= $key === 'nominations' ? 'true' : 'false' ?>"
                <?= $key === 'nominations' ? '' : 'tabindex="-1"' ?> data-aw-tab="<?= $key ?>"
            ><?= htmlspecialchars($label) ?></button>
        <?php endforeach; ?>
    </div>

    <?php foreach ($tabs as $key => $label): ?>
        <section class="akd-aw-panel" id="awPanel-<?= $key ?>" role="tabpanel" aria-labelledby="awTab-<?= $key ?>"
            data-aw-panel="<?= $key ?>"<?= $key === 'nominations' ? '' : ' hidden' ?>
        >
            <?php if (isset($soon[$key])): ?>
                <div class="akd-aw-card akd-aw-empty">
                    <span class="akd-aw-empty__icon" aria-hidden="true"><i class="fa-solid fa-screwdriver-wrench"></i></span>
                    <h2 class="akd-aw-empty__title"><?= htmlspecialchars($label) ?></h2>
                    <p class="akd-aw-empty__text"><?= htmlspecialchars($soon[$key]) ?></p>
                </div>
            <?php endif; ?>
        </section>
    <?php endforeach; ?>
</div>

<script type="application/json" id="akdAnaaResultsData"<?= Nonce::attr() ?>>
    <?= json_encode(
        $resultsBootstrap,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?>
</script>