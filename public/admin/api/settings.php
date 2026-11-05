<?php
declare(strict_types=1);

// Admin and moderator entry point. Members are rejected server-side.
$settingsAllowedRoles = ['admin', 'moderator'];
require __DIR__ . '/../../../includes/settings-api.php';