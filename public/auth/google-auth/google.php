<?php
require_once __DIR__ . '/../../../bootstrap.php';

use App\Auth\GoogleAuth;
use App\Auth\GoogleClient;
use App\Core\Logger;

try {
    $google = new GoogleAuth($db, new GoogleClient(), $auth);
} catch (\Throwable $e) {
    // Not configured, or a saved override can't be read. The message holds no secrets.
    Logger::error($e);
    $_SESSION['oauth_error'] = 'Google sign-in isn’t available right now. Please use your email and password.';
    header('Location: /login');
    exit;
}

$google->redirect();