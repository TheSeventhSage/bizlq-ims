<?php
/**
 * Minimal CLI migration runner (NFR-MAINT-01 / ROADMAP Phase 0.2).
 *
 * Tracks applied files in `schema_migrations` and applies pending ones in order.
 * First run establishes a baseline: if the tracker is empty but the DB is already
 * set up, migrations up to 008 (the hand-applied ones) are marked applied so they
 * are never re-run.
 *
 * Usage:
 *   php database/migrate.php            apply pending migrations
 *   php database/migrate.php --status   list applied / pending, apply nothing
 *   php database/migrate.php --confirm-backup   required by data conversions (e.g. 024) on a
 *                                       database that holds rows: take a backup first
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

define('IMS_NO_TENANT_SESSION', true); // no tenant session in a CLI tool
require_once __DIR__ . '/../src/bootstrap.php';

$dir = __DIR__ . '/migrations';
$pdo = Database::getInstance();

// 1. Tracker table.
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS `schema_migrations` (
       `version`    VARCHAR(191) NOT NULL,
       `applied_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
       PRIMARY KEY (`version`)
     ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
);

// A migration is a .sql file, or a .php file for changes that need logic (a verified data
// conversion). A .php migration runs with $pdo and $argv in scope and signals failure by throwing.
$files = array_map('basename', array_merge(glob($dir . '/*.sql'), glob($dir . '/*.php')));
sort($files);
$applied = array_column(Database::fetchAll('SELECT version FROM schema_migrations'), 'version');

// 2. Baseline on first run against an already-provisioned DB.
if (empty($applied)) {
    $isSetUp = (int)$pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'users'"
    )->fetchColumn() > 0;

    if ($isSetUp) {
        $stmt = $pdo->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (?)');
        foreach ($files as $f) {
            if (preg_match('/^00[1-8]_/', $f)) { $stmt->execute([$f]); }
        }
        $applied = array_column(Database::fetchAll('SELECT version FROM schema_migrations'), 'version');
        fwrite(STDOUT, "Baseline: marked existing migrations (<= 008) as applied.\n");
    }
}

// --status
if (in_array('--status', $argv, true)) {
    foreach ($files as $f) {
        fwrite(STDOUT, (in_array($f, $applied, true) ? '[applied] ' : '[PENDING] ') . $f . "\n");
    }
    exit;
}

// 3. Apply pending in order.
$pending = array_values(array_diff($files, $applied));
if (empty($pending)) { fwrite(STDOUT, "Up to date. Nothing to apply.\n"); exit; }

$record = $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)');
foreach ($pending as $f) {
    fwrite(STDOUT, "Applying {$f} ... ");
    try {
        // DDL auto-commits in MySQL, so we do not wrap in a transaction. Migrations
        // must therefore be written idempotently (IF NOT EXISTS / repeatable MODIFY).
        if (str_ends_with($f, '.php')) {
            (static function (PDO $pdo, string $file, array $argv) { require $file; })($pdo, $dir . '/' . $f, $argv);
        } else {
            $pdo->exec(file_get_contents($dir . '/' . $f));
        }
        $record->execute([$f]);
        fwrite(STDOUT, "OK\n");
    } catch (Throwable $e) {
        fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
        exit(1);
    }
}
fwrite(STDOUT, "Done.\n");
