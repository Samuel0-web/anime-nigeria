<?php
// public/admin/awards/anca.php
// Community Awards admin pages. Only Setup exists for now; Overview and Review & results are added when built.

use App\Core\Logger;
use App\Services\Anca\AncaAccess;
use App\Services\Anca\AncaCategoryService;
use App\Services\Anca\AncaEditionService;
use App\Services\AnnouncementService;
use App\Services\Awards\Vocabulary;

$ancaPages = [
    'setup' => [
        'title' => 'Setup',
        'description' => 'The Community Awards edition, its periods and categories.',
        'key' => 'anca-setup',
    ],
];

$ancaSection = isset($section) && is_string($section) ? $section : 'setup';

if (!isset($ancaPages[$ancaSection])) {
    http_response_code(404);
    require __DIR__ . '/../../404.php';
    exit;
}

$ancaPage = $ancaPages[$ancaSection];
$page_title = 'Community Awards: ' . $ancaPage['title'];
$page_description = $ancaPage['description'];
$page_key = $ancaPage['key'];

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Community Awards', 'url' => null],
    ['label' => $ancaPage['title'], 'url' => null],
];

require_once __DIR__ . '/../partials/header.php';

$accentConfig = AnnouncementService::accents();
$accents = [];

foreach (Vocabulary::ACCENTS as $token) {
    if (isset($accentConfig[$token])) {
        $accents[$token] = $accentConfig[$token];
    }
}

$ancaBootstrap = [
    'loadError' => false,
    'canManage' => AncaAccess::allows($auth->user(), AncaAccess::SETUP),
    'edition' => null,
    'categories' => [],
    'accents' => $accents,
    'eligibility' => AncaCategoryService::ELIGIBILITY,
    'defaultYear' => (int) gmdate('Y'),
];

try {
    $ancaBootstrap['edition'] = AncaEditionService::make()->active();

    if ($ancaBootstrap['edition'] !== null) {
        $listed = AncaCategoryService::make()->list((int) $ancaBootstrap['edition']['id']);
        $ancaBootstrap['categories'] = $listed['items'] ?? [];
    }
} catch (\Throwable $e) {
    Logger::error($e);
    $ancaBootstrap['loadError'] = true;
}
?>

<main class="akd-content">
    <?php require __DIR__ . '/../partials/page-header.php'; ?>

    <div class="akd-aw">
        <?php require __DIR__ . '/partials/anca-setup.php'; ?>
    </div>
</main>

<?php require_once __DIR__ . '/../partials/footer.php'; ?>