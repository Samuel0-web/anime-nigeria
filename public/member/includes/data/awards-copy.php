<?php
// public/member/includes/data/awards-copy.php
declare(strict_types=1);

/**
 * Wording for every state a member can see, keyed by the state MemberAwardsService reports. Copy only: no data,
 * no years. `{year}` is replaced with the edition's year. A null 'primary' or 'cta' means that block is not shown.
 * 'active' on a page block means its interactive part is available (form, ballot) or, on the winners page,
 * that winners are revealed.
 */
$overview = '/member/awards/overview';
$nominationsPage = '/member/awards/nominations';
$votingPage = '/member/awards/voting';
$winnersPage = '/member/awards/winners';
$how = '/community/awards';
$hero = 'Celebrating the anime, characters and moments chosen by the Anime Nigeria community.';

$page = static fn (string $status, string $heading, string $description, bool $on = false,
    ?string $ctaLabel = 'ANAA Overview', ?string $ctaLink = '/member/awards/overview'): array => [
    'statusLabel' => $status, 'heading' => $heading, 'description' => $description,
    'active' => $on, 'ctaLabel' => $ctaLabel, 'ctaLink' => $ctaLink,
];

return [
    'none' => [
        'badge' => 'No Edition Running',
        'headline' => 'Anime Awards',
        'heroDescription' => 'No awards edition is running right now. When the next one is announced, it will appear here.',
        'primary' => ['How ANAA Works', $how], 'secondary' => null, 'cta' => null,
        'categoryCtaLabel' => '', 'categoryLink' => null,
        'nominations' => $page('No Edition', 'There is nothing to nominate right now.', 'Nominations open as part of an awards edition, and none is running at the moment.'),
        'voting' => $page('No Edition', 'There is nothing to vote on right now.', 'Voting takes place as part of an awards edition, and none is running at the moment.'),
        'winners' => $page('No Edition', 'There are no current winners.', 'Winners are shown here once an awards edition has finished.'),
    ],

    'coming_soon' => [
        'badge' => 'Coming Soon',
        'headline' => 'ANAA {year}',
        'heroDescription' => 'The Anime Nigeria Anime Awards return soon, chosen entirely by the community. Nominations open shortly.',
        'primary' => ['How ANAA Works', $how], 'secondary' => null,
        'cta' => ['The countdown has started.', "Nominations open soon. Get ready to put this year's favourites forward.", 'How ANAA Works', $how],
        'categoryCtaLabel' => 'Coming soon', 'categoryLink' => null,
        'nominations' => $page('Nominations Open Soon', 'Get ready to put your favourites forward.', "Nominations for ANAA {year} haven't opened yet. Here's what you'll be able to nominate once they do."),
        'voting' => $page('Voting Not Open', "Voting hasn't started yet.", 'Nominations open first, then the community narrows the field, then voting begins. Check back once nominations are underway.'),
        'winners' => $page('Winners Coming Soon', "The winners haven't been revealed yet.", 'The winners will be revealed once the awards season reaches its final stage.'),
    ],

    'nominations_scheduled' => [
        'badge' => 'Nominations Soon',
        'headline' => 'ANAA {year}',
        'heroDescription' => 'Nominations for ANAA {year} are about to open. Get ready to put your favourites forward.',
        'primary' => ['How ANAA Works', $how], 'secondary' => null,
        'cta' => ['Nominations are about to open.', 'The nominations period starts soon. Think about the anime, characters and moments that deserve recognition.', 'How ANAA Works', $how],
        'categoryCtaLabel' => 'Opens soon', 'categoryLink' => null,
        'nominations' => $page('Opening Soon', 'Nominations are about to open.', "The nominations period for ANAA {year} hasn't started yet. Come back when it opens."),
        'voting' => $page('Voting Not Open', 'Voting opens once nominations close.', 'The community will put nominees forward first. Voting begins as soon as nominations wrap up.'),
        'winners' => $page('Winners Not Yet Determined', 'Winners come later.', 'Winners are decided after nominations and voting close.'),
    ],

    'nominations_open' => [
        'badge' => 'Nominations Open',
        'headline' => 'ANAA {year}',
        'heroDescription' => $hero,
        'primary' => ['Nominate Now', $nominationsPage], 'secondary' => null,
        'cta' => ['Put your favourites forward.', 'Nominations are entirely community driven. If you loved it this year, now is the time to say so.', 'Nominate Now', $nominationsPage],
        'categoryCtaLabel' => 'Nominate now', 'categoryLink' => $nominationsPage,
        'nominations' => $page('Nominations Open', 'Nominate your favourites', 'Think an anime, character or moment deserves recognition? Put it forward for the Anime Nigeria Anime Awards.', true, null, null),
        'voting' => $page('Voting Not Open', 'Voting opens once nominations close.', 'The community is still putting forward nominees. Voting begins as soon as nominations wrap up.', false, 'Nominate Now', $nominationsPage),
        'winners' => $page('Winners Not Yet Determined', 'Nominations are open. Winners come later.', 'The community is still putting nominees forward. Winners are decided after nominations and voting close.', false, 'Nominate Now', $nominationsPage),
    ],

    'nominations_review' => [
        'badge' => 'Nominations Closed',
        'headline' => 'ANAA {year}',
        'heroDescription' => 'Nominations are closed. The community’s picks are being reviewed ahead of voting.',
        'primary' => ['How ANAA Works', $how], 'secondary' => null, 'cta' => null,
        'categoryCtaLabel' => 'Under review', 'categoryLink' => null,
        'nominations' => $page('Nominations Closed', 'Nominations are closed.', 'The community has submitted its picks and they are being reviewed. The nominees are announced when voting opens.'),
        'voting' => $page('Voting Not Open', 'Voting opens once the nominees are confirmed.', 'The community’s picks are being reviewed. Voting begins as soon as the nominees are confirmed.'),
        'winners' => $page('Winners Not Yet Determined', 'Nominations are being reviewed.', 'Winners are decided after nominations and voting close.'),
    ],

    'voting_scheduled' => [
        'badge' => 'Voting Soon',
        'headline' => 'ANAA {year}',
        'heroDescription' => 'The nominees are set. Voting for ANAA {year} opens soon.',
        'primary' => ['How ANAA Works', $how], 'secondary' => null, 'cta' => null,
        'categoryCtaLabel' => 'Voting soon', 'categoryLink' => null,
        'nominations' => $page('Nominations Closed', 'Nominations are closed.', 'The community has submitted its picks and the nominees are set. Voting opens soon.'),
        'voting' => $page('Voting Opens Soon', 'The nominees are set.', "Voting for ANAA {year} hasn't opened yet. Come back when it does."),
        'winners' => $page('Winners Not Yet Determined', "Voting hasn't started yet.", 'Winners are decided after voting closes.'),
    ],

    'voting_open' => [
        'badge' => 'Voting Open',
        'headline' => 'ANAA {year}',
        'heroDescription' => $hero,
        'primary' => ['Vote Now', $votingPage], 'secondary' => null,
        'cta' => ['Make your voice heard.', "The community has chosen the nominees. Now it's time to decide who takes home the award.", 'Vote in ANAA', $votingPage],
        'categoryCtaLabel' => 'Vote now', 'categoryLink' => $votingPage,
        'nominations' => $page('Nominations Closed', 'Nominations are closed.', 'The community has submitted its picks. Voting is now open.', false, 'Vote Now', $votingPage),
        'voting' => $page('Voting Open', 'Cast your vote', "One nominee per category, once a day. Your picks stay editable until you cast today's votes.", true, null, null),
        'winners' => $page('Voting Underway', 'The community is deciding the winners.', 'Voting is currently open. Winners will be revealed once voting closes and the results are confirmed.', false, 'Vote Now', $votingPage),
    ],

    'voting_review' => [
        'badge' => 'Voting Closed',
        'headline' => 'ANAA {year}',
        'heroDescription' => 'Voting has closed. The results are being reviewed and the winners will be announced once they are confirmed.',
        'primary' => ['How ANAA Works', $how], 'secondary' => null, 'cta' => null,
        'categoryCtaLabel' => 'Results pending', 'categoryLink' => null,
        'nominations' => $page('Nominations Closed', 'Nominations are closed.', 'The nomination period has ended. Voting has closed too, and the results are being reviewed.'),
        'voting' => $page('Voting Closed', 'Voting has closed.', 'The results are being reviewed. The winners will be announced once they are confirmed.'),
        'winners' => $page('Results Under Review', 'The results are being reviewed.', 'Voting has closed. The winners will be revealed once the results are confirmed.'),
    ],

    'winners' => [
        'badge' => 'Winners Live',
        'headline' => 'ANAA {year}',
        'heroDescription' => 'The results are in. See who the Anime Nigeria community crowned this year.',
        'primary' => ['View Winners', $winnersPage], 'secondary' => null,
        'cta' => ['The results are in.', 'See every category winner, chosen from start to finish by the Anime Nigeria community.', 'View Winners', $winnersPage],
        'categoryCtaLabel' => 'See the winner', 'categoryLink' => $winnersPage,
        'nominations' => $page('Nominations Closed', 'The nomination period has ended.', 'The award season has moved to the results stage.', false, 'View Winners', $winnersPage),
        'voting' => $page('Voting Closed', 'Voting has ended.', 'The results are in. See who the community crowned this year.', false, 'View Winners', $winnersPage),
        'winners' => $page('Winners Revealed', 'The winners have been revealed.', $hero, true, 'Back to ANAA', $overview),
    ],
];