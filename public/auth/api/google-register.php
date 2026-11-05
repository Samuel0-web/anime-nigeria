<?php
require_once __DIR__ . '/../../../bootstrap.php';

use App\Auth\GoogleAuth;
use App\Core\Logger;
header('Content-Type: application/json');

try {
    // Finishing sign-up only reads the verified details already held in the session. It makes no
    // call to Google, so it must not depend on the Google credentials being configured.
    $google = new GoogleAuth($db, null, $auth);

    $result = $google->completeRegistration([
        'terms' => $_POST['terms'] ?? '',
    ]);

    if ($result === false) {
        http_response_code(422);

        echo json_encode([
            'success' => false,
            'errors' => [
                'terms' => $google->error(),
            ],
        ]);

        exit;
    }

    http_response_code(201);

    echo json_encode([
        'success' => true,
        'redirect' => $result['redirect'],
    ]);

} catch (Throwable $e) {
    Logger::error($e);
    http_response_code(500);

    echo json_encode([
        'success' => false,
        'message' => 'Something went wrong.',
    ]);
}