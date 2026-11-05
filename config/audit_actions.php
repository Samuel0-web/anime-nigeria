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
    ],
];