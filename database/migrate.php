<?php
/**
 * Applies pending migrations with the shared core runner.
 *
 *   php database/migrate.php                   apply pending migrations
 *   php database/migrate.php --status          list applied and pending, apply nothing
 *   php database/migrate.php --confirm-backup  lets data conversions (e.g. 024) touch a database with rows
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

// An older database, set up by hand, already has 001 to 008.
$baseline = static function (PDO $pdo, array $files): array {
    $isSetUp = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'users'")->fetchColumn() > 0;
    if (!$isSetUp) return [];
    fwrite(STDOUT, "Baseline: marked existing migrations (<= 008) as applied.\n");
    return array_values(array_filter($files, fn($f) => preg_match('/^00[1-8]_/', $f)));
};
$migrator = new Bizlq\Core\Migrator(Database::getInstance(), __DIR__ . '/migrations', $baseline);

if (in_array('--status', $argv, true)) {
    foreach ($migrator->status() as $f => $done) fwrite(STDOUT, ($done ? '[applied] ' : '[PENDING] ') . $f . "\n");
    exit(0);
}
exit($migrator->run(static function (string $line): void { fwrite(str_starts_with($line, 'FAILED') ? STDERR : STDOUT, $line); }, $argv));
