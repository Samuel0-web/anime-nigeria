<?php
require_once __DIR__ . '/../bootstrap.php';

use App\Services\NotificationService;

$userId = (int) ($argv[1] ?? 0);

var_dump(NotificationService::send(
    userId: $userId,
    type: 'achievement',
    title: 'Achievement unlocked',
    description: 'You unlocked the Shonen Marathon badge.',
));

// Admins only: moderators are filtered out by the type's roles.
var_dump(NotificationService::sendToRole(['admin', 'moderator'], 'system', 'Test system notice'));

// Admins and moderators, each with their own row.
var_dump(NotificationService::sendToRole(['admin', 'moderator'], 'blog', 'Test blog notice',
    url: '/admin/blog', ctaLabel: 'Open blog'));