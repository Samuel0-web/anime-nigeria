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
];