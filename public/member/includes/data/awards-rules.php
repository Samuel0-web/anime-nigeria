<?php
// public/member/includes/data/awards-rules.php
declare(strict_types=1);

/** Plain-language eligibility rules, per entry type. Wording only. */
return [
    'anime' => [
        'label' => 'Anime',
        'items' => [
            'Must have officially released during the eligible period.',
            'Must be a series, film, OVA or other supported format.',
            'Must have had an eligible public release.',
        ],
    ],
    'character' => [
        'label' => 'Characters',
        'items' => [
            'Must appear in an eligible anime.',
            "The character's appearance must fall within the eligible award scope.",
        ],
    ],
    'openingEnding' => [
        'label' => 'Openings & Endings',
        'items' => [
            'Must belong to an eligible anime.',
            'Must have been released as part of the eligible anime during the award period.',
        ],
    ],
    'fight' => [
        'label' => 'Fights & Moments',
        'items' => [
            'Must occur in an eligible anime.',
            'Must have occurred within the eligible award period.',
        ],
    ],
];