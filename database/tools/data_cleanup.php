<?php
// Removes rows of deleted businesses and ledger rows for missing sales.
// Usage: php database/tools/data_cleanup.php [--db=name] [--confirm]
require_once __DIR__ . '/../../config/config.php';

$opts = getopt('', ['db:', 'confirm']);
$dbName = $opts['db'] ?? DB_NAME;
$apply = isset($opts['confirm']);
$pdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $dbName . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$tables = $pdo->query("SELECT table_name FROM information_schema.columns WHERE table_schema = " . $pdo->quote($dbName)
    . " AND column_name = 'tenant_id' AND table_name <> 'tenants' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
$jobs = [];
foreach ($tables as $t) {
    $jobs["{$t}: rows of a deleted business"] = "FROM `{$t}` WHERE tenant_id IS NOT NULL AND tenant_id NOT IN (SELECT id FROM tenants)";
}
$jobs['financial_ledger: rows for a missing sale'] = "FROM financial_ledger WHERE reference_type = 'sale' AND reference_id NOT IN (SELECT id FROM sales)";

echo ($apply ? 'Cleaning ' : 'Dry run on ') . $dbName . "\n";
$pdo->beginTransaction();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$total = 0;
foreach ($jobs as $label => $where) {
    $n = (int)$pdo->query("SELECT COUNT(*) {$where}")->fetchColumn();
    if ($n === 0) continue;
    if ($apply) $pdo->exec("DELETE {$where}");
    printf("  %-60s %d\n", $label, $n);
    $total += $n;
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
$apply ? $pdo->commit() : $pdo->rollBack();
echo $apply ? "{$total} row(s) deleted.\n" : "{$total} row(s) would be deleted. Run again with --confirm after a backup.\n";
