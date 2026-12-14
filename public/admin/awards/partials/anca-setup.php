<?php
// public/admin/awards/partials/anca-setup.php
// Expects $ancaBootstrap. The panels are rendered by resources/js/admin/anca-setup.js.
/** @var array<string, mixed> $ancaBootstrap */

use App\Security\Nonce;

$tabs = ['edition' => 'Edition', 'periods' => 'Periods', 'categories' => 'Categories'];
?>
<div class="akd-aw-setup" id="akdAncaSetup">
    <div class="akd-aw-tabs" role="tablist" aria-label="Setup sections">
        <?php foreach ($tabs as $key => $label): ?>
            <button type="button" class="akd-aw-tabs__tab" role="tab" id="ancaTab-<?= $key ?>"
                aria-controls="ancaPanel-<?= $key ?>" aria-selected="<?= $key === 'edition' ? 'true' : 'false' ?>"
                <?= $key === 'edition' ? '' : 'tabindex="-1"' ?> data-aw-tab="<?= $key ?>"
            ><?= htmlspecialchars($label) ?></button>
        <?php endforeach; ?>
    </div>

    <?php foreach ($tabs as $key => $label): ?>
        <section class="akd-aw-panel" id="ancaPanel-<?= $key ?>" role="tabpanel" aria-labelledby="ancaTab-<?= $key ?>"
            data-aw-panel="<?= $key ?>"<?= $key === 'edition' ? '' : ' hidden' ?>
        ></section>
    <?php endforeach; ?>
</div>

<script type="application/json" id="akdAncaSetupData"<?= Nonce::attr() ?>>
    <?= json_encode(
        $ancaBootstrap,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?>
</script>