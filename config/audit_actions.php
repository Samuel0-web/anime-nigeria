<?php
/**
 * The audit vocabulary. An action that is not listed cannot be written. Metadata is an
 * ALLOW-LIST: only the keys named here are stored, values are reduced to short scalars,
 * everything else is dropped. Never add a key that could carry a secret.
 *
 * To audit another module, add its resource type and actions here, then call
 *   AuditService::record('module.thing.changed', 'module', $id, 'success', [...], AuditService::actorFrom($user));
 */
return [
    'resources' => [
        'step_up' => 'Verification',
        'system_config' => 'System configuration',
        'audit_log' => 'Audit log',
        'anaa_edition' => 'ANAA edition',
        'anaa_category' => 'ANAA category',
        'anaa_entry' => 'ANAA catalogue entry',
        'anca_edition' => 'ANCA edition',
        'anca_category' => 'ANCA category',
    ],

    'actions' => [
        'step_up.challenge_issued' => ['label' => 'Verification code sent', 'resource' => 'step_up', 'metadata' => ['scope', 'method']],
        'step_up.challenge_failed' => ['label' => 'Verification code could not be sent', 'resource' => 'step_up', 'metadata' => ['scope', 'reason']],
        'step_up.verified' => ['label' => 'Verification succeeded', 'resource' => 'step_up', 'metadata' => ['scope', 'method']],
        'step_up.verification_failed' => ['label' => 'Verification failed', 'resource' => 'step_up', 'metadata' => ['scope', 'method', 'attempts_left']],
        'step_up.rate_limited' => ['label' => 'Verification rate limit reached', 'resource' => 'step_up', 'metadata' => ['scope', 'limit']],
        'step_up.grant_rejected' => ['label' => 'Protected change refused (no valid verification)', 'resource' => 'step_up', 'metadata' => ['scope', 'reason']],

        'system_config.smtp.updated' => ['label' => 'Email delivery settings changed', 'resource' => 'system_config', 'metadata' => ['changed', 'source_before', 'reason']],
        'system_config.smtp.reset' => ['label' => 'Email delivery settings reset', 'resource' => 'system_config', 'metadata' => ['reason']],
        'system_config.maintenance.updated' => ['label' => 'Maintenance mode changed', 'resource' => 'system_config', 'metadata' => ['enabled', 'previous_enabled', 'message_changed', 'reason']],
        'system_config.google_oauth.updated' => ['label' => 'Google sign-in settings changed', 'resource' => 'system_config', 'metadata' => ['changed', 'source_before', 'reason']],
        'system_config.google_oauth.reset' => ['label' => 'Google sign-in settings reset', 'resource' => 'system_config', 'metadata' => ['reason']],
        'system_config.change_notified' => ['label' => 'Security notice emailed', 'resource' => 'system_config', 'metadata' => ['scope', 'reason']],
        'system_config.recovery' => ['label' => 'Recovered from the server console', 'resource' => 'system_config', 'metadata' => ['target']],

        'audit.access_denied' => ['label' => 'Audit log access denied', 'resource' => 'audit_log', 'metadata' => ['surface']],

        'anaa.edition.created' => ['label' => 'Anime Awards edition created', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'activated']],
        'anaa.edition.updated' => ['label' => 'Anime Awards edition settings changed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'changed']],
        'anaa.edition.activated' => ['label' => 'Anime Awards edition activated', 'resource' => 'anaa_edition', 'metadata' => ['award_year']],
        'anaa.edition.runoff_configured' => ['label' => 'Anime Awards runoff rules saved', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'voter_scope', 'duration_days', 'fallback_method']],
        'anaa.window.updated' => ['label' => 'Anime Awards period dates changed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'phase', 'first_day', 'last_day', 'previous_first_day', 'previous_last_day']],

        'anaa.category.created' => ['label' => 'Anime Awards category created', 'resource' => 'anaa_category', 'metadata' => ['award_year', 'slug']],
        'anaa.category.updated' => ['label' => 'Anime Awards category changed', 'resource' => 'anaa_category', 'metadata' => ['award_year', 'slug', 'changed']],
        'anaa.category.deleted' => ['label' => 'Anime Awards category deleted', 'resource' => 'anaa_category', 'metadata' => ['award_year', 'slug']],
        'anaa.category.reordered' => ['label' => 'Anime Awards categories reordered', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'count']],
        'anaa.entry.created' => ['label' => 'Catalogue entry created', 'resource' => 'anaa_entry', 'metadata' => ['entry_type', 'title']],
        'anaa.entry.updated' => ['label' => 'Catalogue entry changed', 'resource' => 'anaa_entry', 'metadata' => ['entry_type', 'changed']],
        'anaa.entry.archived' => ['label' => 'Catalogue entry archived', 'resource' => 'anaa_entry', 'metadata' => ['entry_type', 'title']],
        'anaa.entry.restored' => ['label' => 'Catalogue entry restored', 'resource' => 'anaa_entry', 'metadata' => ['entry_type', 'title']],
        'anaa.eligibility.updated' => ['label' => 'Entry eligibility changed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'entry_id', 'eligible', 'is_new', 'cascaded']],
        'anaa.eligibility.bulk_updated' => ['label' => 'Entry eligibility changed in bulk', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'eligible', 'count', 'cascaded']],

        'anaa.shortlist.added' => ['label' => 'Shortlist candidates added', 'resource' => 'anaa_category', 'metadata' => ['award_year', 'slug', 'count']],
        'anaa.shortlist.removed' => ['label' => 'Shortlist candidates removed', 'resource' => 'anaa_category', 'metadata' => ['award_year', 'slug', 'count']],
        'anaa.shortlist.published' => ['label' => 'Shortlist published', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'categories', 'candidates']],
        'anaa.shortlist.unpublished' => ['label' => 'Shortlist unpublished', 'resource' => 'anaa_edition', 'metadata' => ['award_year']],
        'anaa.phase.transitioned' => ['label' => 'Anime Awards phase changed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'from_phase', 'to_phase']],
        
        'anaa.window.closed_early' => ['label' => 'Nominations closed early', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'phase', 'reason']],
        'anaa.change_notified' => ['label' => 'Anime Awards security notice emailed', 'resource' => 'anaa_edition', 'metadata' => ['scope', 'reason']],
        'anaa.rankings.generated' => ['label' => 'Nomination rankings generated', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'categories', 'candidates']],
        'anaa.nominees.confirmed' => ['label' => 'Official nominees confirmed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'categories', 'nominees', 'exceptions', 'reason']],
        
        'anaa.voting.closed_early' => ['label' => 'Voting closed early', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'phase', 'reason']],
        'anaa.runoff.closed_early' => ['label' => 'Runoff closed early', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'slug', 'reason']],
        'anaa.runoffs.closed_early_all' => ['label' => 'All open runoffs closed early', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'categories', 'slugs', 'reason']],

        'anaa.results.calculated' => ['label' => 'Anime Awards results calculated', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'revision', 'reason', 'categories', 'ties']],
        'anaa.votes.invalidated' => ['label' => 'Banned member\'s votes removed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'user_id', 'votes', 'runoff_votes', 'categories', 'revision']],

        'anaa.runoffs.started' => ['label' => 'Runoffs started', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'categories', 'revision', 'reason']],
        'anaa.runoff.reviewed' => ['label' => 'Runoff review decision recorded', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'slug', 'decision', 'revision', 'reason']],
        'anaa.fallback.recorded' => ['label' => 'Winner selection recorded', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'slug', 'nominee_id', 'revision', 'reason']],
        'anaa.fallback.confirmed' => ['label' => 'Winner selection confirmed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'slug', 'nominee_id', 'revision', 'reason']],
        'anaa.results.confirmed' => ['label' => 'Results confirmed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'revision', 'categories', 'acknowledged', 'reason']],
        'anaa.winners.published' => ['label' => 'Winners published', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'revision', 'categories', 'reason']],

        'anaa.edition.archived' => ['label' => 'Anime Awards edition archived', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'categories', 'nominees', 'images', 'checksum', 'campaign', 'reason']],

        'anaa.pick.added' => ['label' => 'Community Pick added', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'entry_id', 'title', 'accent']],
        'anaa.pick.updated' => ['label' => 'Community Pick changed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'entry_id', 'title', 'changed']],
        'anaa.pick.removed' => ['label' => 'Community Pick removed', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'entry_id', 'title']],
        'anaa.pick.reordered' => ['label' => 'Community Picks reordered', 'resource' => 'anaa_edition', 'metadata' => ['award_year', 'count']],

        'anca.edition.created' => ['label' => 'Community Awards edition created', 'resource' => 'anca_edition', 'metadata' => ['award_year']],
        'anca.edition.updated' => ['label' => 'Community Awards edition settings changed', 'resource' => 'anca_edition', 'metadata' => ['award_year', 'changed']],
        'anca.period.updated' => ['label' => 'Community Awards period dates changed', 'resource' => 'anca_edition', 'metadata' => ['award_year', 'kind', 'first_day', 'last_day', 'previous_first_day', 'previous_last_day']],
        'anca.phase.transitioned' => ['label' => 'Community Awards phase changed', 'resource' => 'anca_edition', 'metadata' => ['award_year', 'from_phase', 'to_phase']],
        'anca.category.created' => ['label' => 'Community Awards category created', 'resource' => 'anca_category', 'metadata' => ['award_year', 'slug', 'eligibility']],
        'anca.category.updated' => ['label' => 'Community Awards category changed', 'resource' => 'anca_category', 'metadata' => ['award_year', 'slug', 'changed']],
        'anca.category.deleted' => ['label' => 'Community Awards category deleted', 'resource' => 'anca_category', 'metadata' => ['award_year', 'slug']],
        'anca.category.reordered' => ['label' => 'Community Awards categories reordered', 'resource' => 'anca_edition', 'metadata' => ['award_year', 'count']],
    ],
];