<?php

require_once __DIR__ . '/../bootstrap.php';

use App\Database\Database;

// Only run from CLI
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$db = Database::connection();

$db->exec("CREATE TABLE IF NOT EXISTS migrations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    migration VARCHAR(255) NOT NULL UNIQUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$executed = $db->query("SELECT migration FROM migrations")->fetchAll(PDO::FETCH_COLUMN);

// ANSI helpers
$c = fn(string $code, string $s) => "\033[{$code}m{$s}\033[0m";
$green  = fn($s) => $c('32', $s);
$yellow = fn($s) => $c('33', $s);
$red    = fn($s) => $c('31', $s);
$cyan   = fn($s) => $c('36', $s);
$bold   = fn($s) => $c('1',  $s);
$gray   = fn($s) => $c('90', $s);

// Colored line: "  → name" (icon + name same color)
$line = fn(string $glyph, callable $color, string $name) =>
    "  " . $color($glyph . " " . $name);

// Write without a trailing newline (used for the in-flight line)
$write = fn(string $s) => fwrite(STDOUT, $s);

// Overwrite the current line and finish it with a newline
$replace = fn(string $s) => fwrite(STDOUT, "\r\033[K" . $s . PHP_EOL);

echo $bold("Running migrations...") . PHP_EOL;
echo str_repeat('─', 50) . PHP_EOL;

$ran = 0;
$skipped = 0;

$files = glob(__DIR__ . '/migrations/*.php');

// Filename determines migration order
sort($files, SORT_STRING);

foreach ($files as $file) {
    require_once $file;

    // Full filename without extension.
    // Example: 001_CreateUsersTable
    $name = pathinfo($file, PATHINFO_FILENAME);

    // Remove numeric prefix to get the actual PHP class name.
    // Example: 001_CreateUsersTable -> CreateUsersTable
    $className = preg_replace('/^\d+_/', '', $name);

    $class = 'App\\Database\\Migrations\\' . $className;

    if (!class_exists($class)) {
        echo $line('!', $yellow, $name). $gray(" (class not found)") . PHP_EOL;
        fwrite(STDERR, $red("    Expected class: {$class}") . PHP_EOL);
        exit(1);
    }

    if (in_array($name, $executed, true)) {
        echo $line('·', $cyan, $name) . $gray(" (already run)") . PHP_EOL;
        $skipped++;
        continue;
    }

    // Show "→ name" in place, no newline
    $write($line('→', $cyan, $name));

    try {
        $migration = new $class();
        $migration->up($db);

        $stmt = $db->prepare("INSERT INTO migrations (migration) VALUES (?)");
        $stmt->execute([$name]);

        // Overwrite the running line with the result
        $replace($line('+', $green, $name) . $gray(" applied"));
        $ran++;
    } catch (\Throwable $e) {
        // A database or migration table can exist without migration history (for example,
        // when restoring or copying a database). Reconcile CREATE TABLE migrations that
        // already have their table, rather than treating a baseline as an applied migration.
        if ($e instanceof \PDOException
            && $e->getCode() === '42S01'
            && str_contains($name, '_Create')) {
            $stmt = $db->prepare("INSERT IGNORE INTO migrations (migration) VALUES (?)");
            $stmt->execute([$name]);
            $replace($line('+', $green, $name) . $gray(" already exists; recorded"));
            $ran++;
            continue;
        }

        $replace($line('x', $red, $name) . $gray(" failed"));
        fwrite(STDERR, $red("    " . $e->getMessage()) . PHP_EOL);
        exit(1);
    }
}

echo str_repeat('─', 50) . PHP_EOL;
echo $green("Done.") . " Ran: {$ran}, Skipped: {$skipped}" . PHP_EOL;