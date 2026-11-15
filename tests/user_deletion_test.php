<?php
require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../bootstrap.php';

use App\Database\Database;
use App\Models\User;
use App\Services\BugReportRetentionService;
use App\Services\DeletedAccountPurgeService;

$pdo = Database::connection();
$privateDir = __DIR__ . '/../storage/private/bug-reports';
$avatarDir = __DIR__ . '/../storage/uploads/avatars';
if (!is_dir($privateDir)) {
    mkdir($privateDir, 0777, true);
}
if (!is_dir($avatarDir)) {
    mkdir($avatarDir, 0777, true);
}

$random = bin2hex(random_bytes(4));
$userId = null;
$recentUserId = null;
$reportIds = [];
$attachmentNames = [];
$avatarName = bin2hex(random_bytes(16)) . '.png';
file_put_contents($avatarDir . '/' . $avatarName, 'avatar-data');

$pdo->beginTransaction();

try {
    $email = "deleteflow-{$random}@example.com";
    $username = "deleteflow{$random}";

    $stmt = $pdo->prepare("INSERT INTO users (fullname, username, email, password, avatar, role)
        VALUES (:fullname, :username, :email, :password, :avatar, 'member')");
    $stmt->execute([
        ':fullname' => 'Delete Flow User',
        ':username' => $username,
        ':email' => $email,
        ':password' => password_hash('Secret!123', PASSWORD_DEFAULT),
        ':avatar' => '/storage/uploads/avatars/' . $avatarName,
    ]);

    $userId = (int) $pdo->lastInsertId();

    $reportStmt = $pdo->prepare("INSERT INTO bug_reports (user_id, reporter_username, description, status, ip_address, user_agent)
        VALUES (:user_id, :reporter_username, :description, 'new', '203.0.113.7', 'TestAgent')");

    foreach (['first report', 'second report'] as $description) {
        $reportStmt->execute([
            ':user_id' => $userId,
            ':reporter_username' => 'tester',
            ':description' => $description,
        ]);

        $reportIds[] = (int) $pdo->lastInsertId();
    }

    foreach ($reportIds as $reportId) {
        $storageName = bin2hex(random_bytes(16)) . '.png';
        $attachmentNames[] = $storageName;
        file_put_contents($privateDir . '/' . $storageName, 'png-data');

        $attachStmt = $pdo->prepare("INSERT INTO bug_report_attachments (report_id, sort_order, storage_name, mime_type, size_bytes, width, height)
            VALUES (:report_id, 1, :storage_name, 'image/png', 9, 32, 32)");
        $attachStmt->execute([
            ':report_id' => $reportId,
            ':storage_name' => $storageName,
        ]);
    }

    $service = new BugReportRetentionService($pdo, $privateDir);
    $service->anonymizeForUser($userId);

    $user = new User($pdo);
    if (!$user->softDelete($userId)) {
        throw new RuntimeException('softDelete() returned false.');
    }

    $recentStmt = $pdo->prepare("INSERT INTO users (fullname, username, email, role, deleted_at)
        VALUES ('Recent Delete User', :username, :email, 'member', UTC_TIMESTAMP())");
    $recentStmt->execute([
        ':username' => "recent{$random}",
        ':email' => "recent-{$random}@example.com",
    ]);
    $recentUserId = (int) $pdo->lastInsertId();

    $backdate = $pdo->prepare('UPDATE users SET deleted_at = :deleted_at WHERE id = :id');
    $backdate->execute([
        ':deleted_at' => gmdate('Y-m-d H:i:s', time() - 31 * 86400),
        ':id' => $userId,
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    throw $e;
}

foreach ($reportIds as $reportId) {
    $report = $pdo->query("SELECT user_id, reporter_username FROM bug_reports WHERE id = {$reportId} LIMIT 1")->fetch();
    if ($report === false || $report['user_id'] !== null || $report['reporter_username'] !== null) {
        throw new RuntimeException('Bug report was not anonymized for the deleted account.');
    }

    $attachmentCount = (int) $pdo->query("SELECT COUNT(*) FROM bug_report_attachments WHERE report_id = {$reportId}")->fetchColumn();
    if ($attachmentCount !== 0) {
        throw new RuntimeException('Attachment rows were not removed during anonymization.');
    }
}

foreach ($attachmentNames as $storageName) {
    if (file_exists($privateDir . '/' . $storageName)) {
        throw new RuntimeException('Attachment file still exists after anonymization.');
    }
}

$userRow = $pdo->query("SELECT deleted_at FROM users WHERE id = {$userId} LIMIT 1")->fetch();
if ($userRow === false || $userRow['deleted_at'] === null) {
    throw new RuntimeException('User was not soft-deleted.');
}

$purge = new DeletedAccountPurgeService($pdo, $avatarDir);
$purgeResult = $purge->purgeExpired(null, [$userId, $recentUserId]);
if ($purgeResult['users'] !== 1 || $purgeResult['failed'] !== 0) {
    throw new RuntimeException('30-day account purge did not remove exactly the eligible account.');
}

$purgedUser = $pdo->query("SELECT id FROM users WHERE id = {$userId} LIMIT 1")->fetchColumn();
if ($purgedUser !== false) {
    throw new RuntimeException('Account soft-deleted for more than 30 days still exists.');
}

if (file_exists($avatarDir . '/' . $avatarName)) {
    throw new RuntimeException('Purged account avatar file still exists.');
}

$recentUser = $pdo->query("SELECT id FROM users WHERE id = {$recentUserId} LIMIT 1")->fetchColumn();
if ((int) $recentUser !== $recentUserId) {
    throw new RuntimeException('Recently soft-deleted account was purged before 30 days.');
}

$pdo->beginTransaction();
try {
    $pdo->exec("DELETE FROM bug_report_attachments WHERE report_id IN (" . implode(',', $reportIds) . ")");
    $pdo->exec("DELETE FROM bug_reports WHERE id IN (" . implode(',', $reportIds) . ")");
    $pdo->exec("DELETE FROM users WHERE id = {$recentUserId}");
    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    throw $e;
}

echo "PASS\n";
