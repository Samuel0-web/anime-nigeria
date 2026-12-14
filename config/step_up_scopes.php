<?php
/**
 * One entry per protected operation. A grant is minted for exactly one scope and is accepted
 * only by the mutation that requires that scope.
 *
 * TO PROTECT A NEW OPERATION (for example Google OAuth settings later):
 *   1. add a scope here (e.g. 'google_oauth.update');
 *   2. add its audit actions in config/audit_actions.php;
 *   3. call ProtectedChangeService::execute() with that scope from the mutation endpoint;
 *   4. call requestStepUp({ scope }) in the browser before sending the request.
 * Nothing in StepUpService, the API, the dialog or the notification code changes.
 *
 * label: shown in the verification dialog   verb: completes "to ..." in the code email
 * area:  named in the post-change security notice   roles: users.role values allowed
 */
return [
    'smtp.update' => [
        'label' => 'Change email delivery settings',
        'verb' => 'change the email delivery settings',
        'area' => 'Email delivery (SMTP)',
        'roles' => ['admin'],
    ],
    'smtp.reset' => [
        'label' => 'Reset email delivery settings',
        'verb' => 'reset the email delivery settings to the server defaults',
        'area' => 'Email delivery (SMTP)',
        'roles' => ['admin'],
    ],
    'maintenance.update' => [
        'label' => 'Change maintenance mode',
        'verb' => 'change maintenance mode',
        'area' => 'Maintenance mode',
        'roles' => ['admin'],
    ],
    'google_oauth.update' => [
        'label' => 'Change Google sign-in settings',
        'verb' => 'change the Google sign-in settings',
        'area' => 'Google sign-in (OAuth)',
        'roles' => ['admin'],
    ],
    'google_oauth.reset' => [
        'label' => 'Reset Google sign-in settings',
        'verb' => 'reset the Google sign-in settings to the server defaults',
        'area' => 'Google sign-in (OAuth)',
        'roles' => ['admin'],
    ],
    'anaa.nominees.confirm' => [
        'label' => 'Confirm the official nominees',
        'verb' => 'confirm the official Anime Awards nominees',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'confirmed the official nominees',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.nominations.close' => [
        'label' => 'Close nominations early',
        'verb' => 'close the Anime Awards nominations early',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'closed nominations early',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.voting.close' => [
        'label' => 'Close voting early',
        'verb' => 'close the Anime Awards voting early',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'closed voting early',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.runoffs.start' => [
        'label' => 'Start the runoffs',
        'verb' => 'start the Anime Awards runoffs',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'started the runoffs',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.runoffs.review' => [
        'label' => 'Record a runoff review decision',
        'verb' => 'record a decision about an Anime Awards runoff',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'recorded a runoff review decision',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.runoffs.close' => [
        'label' => 'Close runoffs early',
        'verb' => 'close Anime Awards runoffs early',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'closed runoffs early',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.fallback.confirm' => [
        'label' => 'Confirm a winner selection',
        'verb' => 'confirm an Anime Awards winner selection',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'confirmed a winner selection',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.results.confirm' => [
        'label' => 'Confirm the results',
        'verb' => 'confirm the Anime Awards results',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'confirmed the results',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.winners.publish' => [
        'label' => 'Publish the winners',
        'verb' => 'publish the Anime Awards winners',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'published the winners',
        'roles' => ['admin', 'moderator'],
    ],
    'anaa.edition.archive' => [
        'label' => 'Archive the edition',
        'verb' => 'archive the Anime Awards edition',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'archived the edition',
        'roles' => ['admin'],
    ],
    'anaa.mail_limits.update' => [
        'label' => 'Change ANAA email limits',
        'verb' => 'change the Anime Awards email delivery limits',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'changed the Anime Awards email delivery limits',
        'roles' => ['admin'],
    ],
    'anaa.mail_limits.reset' => [
        'label' => 'Reset ANAA email limits',
        'verb' => 'reset the Anime Awards email delivery limits to the server defaults',
        'area' => 'Anime Awards',
        'notice' => 'award',
        'did' => 'reset the Anime Awards email delivery limits',
        'roles' => ['admin'],
    ],
];