<?php
// public/admin/awards/anaa.php
// The three Anime Awards admin pages (Overview, Setup, Review & results). One file with a whitelist,
// so a route can never name an arbitrary file. Admins and moderators have the same access.

use App\Core\Logger;
use App\Services\Awards\DashboardService;
use App\Services\Awards\EditionService;
use App\Services\AnnouncementService;
use App\Services\Awards\CategoryService;
use App\Services\Awards\Vocabulary;

$anaaPages = [
    'overview' => [
        'title' => 'Overview',
        'description' => 'Where the current edition stands, what comes next, and the history of past editions.',
        'key' => 'anaa-overview',
    ],
    'setup' => [
        'title' => 'Setup',
        'description' => 'The edition, its periods, categories, catalogue and shortlists.',
        'key' => 'anaa-setup',
    ],
    'results' => [
        'title' => 'Review & results',
        'description' => 'Review nominations, run voting, handle runoffs and publish the winners.',
        'key' => 'anaa-results',
    ],
];

$anaaSection = isset($section) && is_string($section) ? $section : 'overview';

if (!isset($anaaPages[$anaaSection])) {
    http_response_code(404);
    require __DIR__ . '/../../404.php';
    exit;
}

$anaaPage = $anaaPages[$anaaSection];
$page_title = 'Anime Awards: ' . $anaaPage['title'];
$page_description = $anaaPage['description'];
$page_key = $anaaPage['key'];

$breadcrumbs = [
    ['label' => 'Dashboard', 'url' => '/home'],
    ['label' => 'Anime Awards', 'url' => $anaaSection === 'overview' ? null : '/admin/awards/anaa'],
];

if ($anaaSection !== 'overview') {
    $breadcrumbs[] = ['label' => $anaaPage['title'], 'url' => null];
}

require_once __DIR__ . '/../partials/header.php';

$overview = null;
$loadError = false;
$setupBootstrap = null;
$resultsBootstrap = null;

$overviewBootstrap = null;

if ($anaaSection === 'overview') {
    try {
        $overview = DashboardService::make()->overview();
    } catch (\Throwable $e) {
        Logger::error($e);
        $loadError = true;
    }

    // Only the six ANAA accents, as on the Setup page (the Community Picks form offers them).
    $accentConfig = AnnouncementService::accents();
    $accents = [];

    foreach (Vocabulary::ACCENTS as $token) {
        if (isset($accentConfig[$token])) {
            $accents[$token] = $accentConfig[$token];
        }
    }

    $overviewBootstrap = [
        'loadError' => $loadError,
        'edition' => ($overview['edition'] ?? null) === null ? null : [
            'id' => (int) $overview['edition']['id'],
            'year' => (int) $overview['edition']['year'],
            'phase' => (string) $overview['edition']['phase'],
        ],
        'accents' => $accents,
    ];
}

if ($anaaSection === 'setup') {
    // Only the six ANAA accents, in their own order, with the labels and colours the announcements use.
    $accentConfig = AnnouncementService::accents();
    $accents = [];

    foreach (Vocabulary::ACCENTS as $token) {
        if (isset($accentConfig[$token])) {
            $accents[$token] = $accentConfig[$token];
        }
    }

    $setupBootstrap = [
        'loadError' => false,
        'edition' => null,
        'editions' => [],
        'defaultYear' => (int) gmdate('Y'),
        'categories' => [],
        'accents' => $accents,
        'vocabulary' => [
            'entry_types' => Vocabulary::ENTRY_TYPES,
            'filters' => Vocabulary::FILTERS,
            'anime_formats' => Vocabulary::ANIME_FORMATS,
            'genders' => Vocabulary::GENDERS,
            'roles' => Vocabulary::ROLES,
            'oe_kinds' => Vocabulary::OE_KINDS,
            'fight_kinds' => Vocabulary::FIGHT_KINDS,
        ],
    ];

    try {
        $setupBootstrap['editions'] = EditionService::make()->list();

        foreach ($setupBootstrap['editions'] as $item) {
            if ($item['is_active']) {
                $setupBootstrap['edition'] = $item;
                break;
            }
        }

        if ($setupBootstrap['edition'] !== null) {
            $listed = CategoryService::make()->list((int) $setupBootstrap['edition']['id']);
            $setupBootstrap['categories'] = $listed['items'] ?? [];
        }
    } catch (\Throwable $e) {
        Logger::error($e);
        $setupBootstrap['loadError'] = true;
    }
}

if ($anaaSection === 'results') {
    $resultsBootstrap = ['loadError' => false, 'edition' => null];

    try {
        foreach (EditionService::make()->list() as $item) {
            if ($item['is_active']) {
                $resultsBootstrap['edition'] = [
                    'id' => (int) $item['id'],
                    'award_year' => (int) $item['award_year'],
                    'phase' => (string) $item['phase'],
                ];
                break;
            }
        }
    } catch (\Throwable $e) {
        Logger::error($e);
        $resultsBootstrap['loadError'] = true;
    }
}
?>

<main class="akd-content">
    <?php require __DIR__ . '/../partials/page-header.php'; ?>

    <div class="akd-aw" id="akdAnaa" data-anaa-page="<?= htmlspecialchars($anaaSection, ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($anaaSection === 'overview'): ?>
            <?php require __DIR__ . '/partials/anaa-overview.php'; ?>
        <?php elseif ($anaaSection === 'setup'): ?>
            <?php require __DIR__ . '/partials/anaa-setup.php'; ?>
        <?php else: ?>
            <?php require __DIR__ . '/partials/anaa-results.php'; ?>
        <?php endif; ?>
    </div>
</main>

<?php require_once __DIR__ . '/../partials/footer.php'; ?>