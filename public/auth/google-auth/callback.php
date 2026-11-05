<?php
require_once __DIR__ . '/../../../bootstrap.php';

use App\Auth\GoogleAuth;
use App\Auth\GoogleClient;
use App\Core\Logger;

try {
    $google = new GoogleAuth($db, new GoogleClient(), $auth);
} catch (\Throwable $e) {
    Logger::error($e);
    $_SESSION['oauth_error'] = 'Google sign-in isn’t available right now. Please use your email and password.';
    header('Location: /login');
    exit;
}

$result = $google->callback($_GET['code'] ?? null, $_GET['state'] ?? null, $_GET['error'] ?? null);

if ($result === false) {
    $_SESSION['oauth_error'] = $google->error();
    header('Location: /login');
    exit;
}

header('Location: ' . $result['redirect']);
exit;