<?php
// public/member/includes/data/awards-view.php
declare(strict_types=1);

use App\Services\Awards\MemberAwardsService;

/**
 * What every member Anime Awards page renders. The database is the source of truth (MemberAwardsService);
 * awards-copy.php and awards-rules.php only supply wording. Nothing here is mock data.
 *
 * Usage in a page:  $awards = require __DIR__ . '/../includes/data/awards-view.php';
 */
return (static function ($auth): array {
    $user = $auth->guest() ? null : $auth->user();
    $awards = MemberAwardsService::make()->view($user);
    $copy = require __DIR__ . '/awards-copy.php';
    $awards['copy'] = $copy[$awards['state']];

    // Eligibility rules for the entry types this edition actually has, in the file's order.
    $rules = require __DIR__ . '/awards-rules.php';
    $awards['rules'] = array_values(array_intersect_key(
        $rules, array_flip(array_column($awards['categories'], 'entryType'))
    ));

    return $awards;
})($auth);