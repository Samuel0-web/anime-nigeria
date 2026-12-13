<?php
/**
 * The interactive voting wizard. All step logic (category navigation, selection, review, submission, download)
 * runs client-side in resources/js/member/awards-voting.js, which is handed the real ballot and this member's own
 * votes for today, and sends votes to /member/api/awards/votes. The server decides every rule.
 *
 * Expects $awards (public/member/includes/data/awards-view.php) from the parent view.
 *
 * @var array<string, mixed> $awards
 */

use App\Security\Nonce;
use App\Services\Awards\MemberAwardsService;

$year   = $awards['edition']['year'] ?? null;
$window = $awards['window'] ?? [];

$categories = array_values(array_filter(
    $awards['categories'],
    static fn (array $category): bool => $category['nominees'] !== []
));

if ($categories === []) {
    return;
}

$voteCategories = [];
foreach ($categories as $category) {
    $voteCategories[] = [
        'slug' => $category['slug'],
        'name' => $category['name'],
        'description' => $category['description'],
        'nominees' => $category['nominees'],
    ];
}

// The member's own most recent saved vote in each category (from any day), for their vote card.
$myVotes = MemberAwardsService::make()->myVotes($auth->guest() ? null : $auth->user());
$latestVotes = [];

foreach ($myVotes as $myVote) {
    $latestVotes[$myVote['slug']] = $myVote['nominee']['id'];
}

$voteData = [
    'endpoint'   => '/member/api/awards/votes',
    'year'       => $year,
    'categories' => $voteCategories,
    'votedToday' => (object) $awards['viewer']['votedToday'],
    'latestVotes' => (object) $latestVotes,
    'logo'       => '/uploads/logos/Group-2.png',
    'window'     => [
        'accepting'   => (bool) ($window['accepting'] ?? false),
        'nextOpensAt' => $window['nextOpensAt'] ?? null,
    ],
];
?>
<div class="akd-vote-topline">
    <p class="akd-vote-topline__label">ANAA <?= htmlspecialchars((string) $year) ?>
        <span class="akd-vote-topline__dot">&middot;</span> Voting
    </p>

    <a href="/member/awards/overview" class="akd-vote-topline__back">
        <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Overview
    </a>
</div>

<section class="akd-vote" data-vote-app>
    <script type="application/json" data-vote-data<?= Nonce::attr() ?>><?= json_encode(
        $voteData,
        JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
    ) ?></script>

    <div class="akd-vote-step" data-vote-step>
        <header class="akd-vote-step__header">
            <button type="button" class="akd-vote-step__nav-btn akd-vote-step__nav-btn--prev" data-vote-prev
                aria-label="Previous category"
            >
                <i class="fa-solid fa-chevron-left" aria-hidden="true"></i>
                <span class="akd-vote-step__nav-label">Previous</span>
            </button>

            <div class="akd-vote-step__center">
                <div class="akd-vote-step__title-row">
                    <h1 class="akd-vote-step__title" data-vote-title></h1>

                    <span class="akd-vote-tooltip-anchor" data-vote-tooltip-anchor>
                        <button type="button" class="akd-vote-step__info"
                            data-vote-info aria-haspopup="true" aria-expanded="false"
                            aria-label="What does this category mean?"
                        >
                            <i class="fa-solid fa-question" aria-hidden="true"></i>
                        </button>

                        <div class="akd-vote-tooltip" data-vote-tooltip role="tooltip" hidden></div>
                    </span>
                </div>

                <div class="akd-vote-progress">
                    <div class="akd-vote-progress__bar">
                        <div class="akd-vote-progress__fill" data-vote-progress-fill></div>
                    </div>
                    <p class="akd-vote-progress__label" data-vote-progress-label></p>
                </div>
            </div>

            <button type="button" class="akd-vote-step__nav-btn akd-vote-step__nav-btn--next" data-vote-next
                aria-label="Next category"
            >
                <span class="akd-vote-step__nav-label">Next</span>
                <i class="fa-solid fa-chevron-right" aria-hidden="true"></i>
            </button>
        </header>

        <p class="akd-vote-step__hint" data-vote-hint hidden>Select a nominee to continue.</p>
        <ul class="akd-vote-nominees" data-vote-nominees role="list"></ul>
    </div>

    <div class="akd-vote-review" data-vote-review hidden>
        <h2 class="akd-vote-review__title">Review Your Votes</h2>

        <p class="akd-vote-review__desc">
            Take a look before you cast today's votes. Tap any category to change your pick. Categories you have
            already voted in today are shown as they stand.
        </p>

        <p class="akd-vote-step__hint" data-vote-review-error role="alert" hidden></p>

        <ul class="akd-vote-review__grid" data-vote-review-grid></ul>

        <div class="akd-vote-review__actions">
            <button type="button" class="akd-award-btn akd-award-btn--primary akd-award-btn--lg" data-vote-submit>
                Cast Today's Votes
            </button>
        </div>
    </div>

    <div class="akd-vote-success" data-vote-success hidden>
        <div class="akd-vote-success__icon">
            <i class="fa-solid fa-circle-check" data-vote-success-icon aria-hidden="true"></i>
        </div>

        <h2 class="akd-vote-success__title" data-vote-success-title></h2>
        <p class="akd-vote-success__desc" data-vote-success-desc></p>

        <div class="akd-award-card" data-award-card data-award-card-live hidden>
            <div class="akd-award-card__stage">
                <canvas class="akd-award-card__canvas" width="1920" height="1080" data-award-card-canvas
                    role="img" aria-label="Your ANAA <?= htmlspecialchars((string) $year) ?> vote card"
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

        <div class="akd-vote-success__actions">
            <a href="/member/awards/overview" class="akd-award-btn akd-award-btn--ghost">
                ANAA Overview
            </a>
        </div>
    </div>
</section>