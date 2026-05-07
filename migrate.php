<?php
/**
 * Simple numbered-file migration runner.
 *
 * Reads *.sql files from migrations/ in sorted order, skips any that have
 * already been recorded in the schema_migrations table, and applies the rest
 * inside individual transactions.
 *
 * Usage:  php migrate.php
 */

require __DIR__ . '/lib/bootstrap.php';

$pdo = db();

// Create tracking table if it doesn't exist.
$pdo->exec('
    CREATE TABLE IF NOT EXISTS schema_migrations (
        version TEXT PRIMARY KEY,
        applied_at TEXT NOT NULL DEFAULT (datetime(\'now\'))
    )
');

// Collect migration files, sorted by name.
$dir = __DIR__ . '/migrations';
if (!is_dir($dir)) {
    echo "No migrations/ directory found — nothing to do.\n";
    exit(0);
}

$files = glob($dir . '/*.sql');
sort($files);

if (empty($files)) {
    echo "No migration files found — nothing to do.\n";
    exit(0);
}

// Determine which have already been applied.
$applied = [];
$stmt = $pdo->query('SELECT version FROM schema_migrations');
foreach ($stmt as $row) {
    $applied[$row['version']] = true;
}

$count = 0;
foreach ($files as $file) {
    $version = basename($file);

    if (isset($applied[$version])) {
        continue;
    }

    $sql = file_get_contents($file);
    if ($sql === false) {
        fwrite(STDERR, "Could not read {$file}\n");
        exit(1);
    }

    try {
        $pdo->beginTransaction();
        $pdo->exec($sql);
        $ins = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
        $ins->execute([$version]);
        $pdo->commit();
        echo "  Applied: {$version}\n";
        $count++;
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "Migration {$version} failed: " . $e->getMessage() . "\n");
        exit(1);
    }
}

if ($count === 0) {
    echo "All migrations already applied.\n";
} else {
    echo "{$count} migration(s) applied.\n";
}
