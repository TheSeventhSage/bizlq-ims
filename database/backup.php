<?php
/**
 * Database backup (NFR-REL-03). Dumps the whole schema + data to database/backups/ with a
 * timestamped filename, then prunes to the most recent N (default 14). Run from cron / Task
 * Scheduler; pairs with docs/BACKUP-DR.md for the tested restore procedure.
 *
 *   php database/backup.php [--keep=N] [--mysqldump=/path/to/mysqldump]
 *
 * Reads DB credentials from config (never hard-coded here). Exit 0 on success, non-zero on failure.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

$opts = getopt('', ['keep::', 'mysqldump::']);
$keep = isset($opts['keep']) ? max(1, (int)$opts['keep']) : 14;

$dir = __DIR__ . '/backups';
if (!is_dir($dir)) { mkdir($dir, 0770, true); }

// Locate mysqldump: explicit flag, then the XAMPP default, then PATH.
$dump = $opts['mysqldump'] ?? null;
if (!$dump) {
    foreach (['C:/xampp/mysql/bin/mysqldump.exe', '/c/xampp/mysql/bin/mysqldump.exe', 'mysqldump'] as $cand) {
        if ($cand === 'mysqldump' || is_file($cand)) { $dump = $cand; break; }
    }
}

$stamp = date('Ymd_His');
$file  = $dir . '/' . DB_NAME . '_backup_' . $stamp . '.sql';

// Password is passed via the MYSQL_PWD env var, NOT the command line (which is visible in process
// listings). Host/user/db come from config.
$env = ['MYSQL_PWD' => DB_PASS] + array_filter($_SERVER, 'is_scalar');
$cmd = escapeshellarg($dump)
     . ' --host=' . escapeshellarg(DB_HOST)
     . ' --user=' . escapeshellarg(DB_USER)
     . ' --single-transaction --routines --triggers --default-character-set=utf8mb4 '
     . escapeshellarg(DB_NAME);

$fp = fopen($file, 'w');
if (!$fp) { fwrite(STDERR, "Cannot open {$file} for writing.\n"); exit(1); }

$descriptors = [1 => $fp, 2 => ['pipe', 'w']];
$proc = proc_open($cmd, $descriptors, $pipes, null, $env);
if (!is_resource($proc)) { fwrite(STDERR, "Failed to start mysqldump.\n"); exit(1); }
$err  = stream_get_contents($pipes[2]); fclose($pipes[2]);
$code = proc_close($proc);
fclose($fp);

if ($code !== 0) {
    @unlink($file);
    Logger::error('Backup failed: ' . trim($err));
    fwrite(STDERR, "Backup FAILED (exit {$code}): " . trim($err) . "\n");
    exit(1);
}

$size = filesize($file);
if ($size < 1024) { // a healthy dump is never this small
    @unlink($file);
    fwrite(STDERR, "Backup looks empty ({$size} bytes) -- aborting.\n");
    exit(1);
}

// Rotation: keep the newest $keep dumps, delete the rest.
$backups = glob($dir . '/' . DB_NAME . '_backup_*.sql');
usort($backups, fn($a, $b) => filemtime($b) <=> filemtime($a));
$pruned = 0;
foreach (array_slice($backups, $keep) as $old) { if (@unlink($old)) $pruned++; }

fwrite(STDOUT, 'Backup OK: ' . basename($file) . ' (' . number_format($size / 1024, 1) . " KB). "
             . 'Kept ' . min(count($backups), $keep) . ", pruned {$pruned}.\n");
exit(0);
