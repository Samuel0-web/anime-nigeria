<?php
declare(strict_types=1);

// Personal settings for any signed-in account. The handler is shared with /admin/api/settings.
$settingsAllowedRoles = ['member', 'moderator', 'admin'];
require __DIR__ . '/../../../includes/settings-api.php';