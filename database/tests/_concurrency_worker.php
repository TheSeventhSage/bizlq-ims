<?php
/**
 * Multi-process concurrency harness for FR-RECON-05 (row-locked sales).
 * Modes are launched as separate OS processes by the bash orchestrator so the sales
 * genuinely race. Not a standalone test - see the orchestrator in the run command.
 */
if (PHP_SAPI !== 'cli') { exit; }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$mode = $argv[1] ?? '';

if ($mode === 'setup') {
    $qty = (float)($argv[2] ?? 5);
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source) VALUES ('__CONC_TEST__','conc@bizlq.local','free','none')");
    $t = (int)Database::lastInsertId();
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'ConcCat_' . $t . '_' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,'RaceItem',5,10,'pieces',0)", [$t, $c]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    echo "{$t} {$p}\n";
    exit;
}

if ($mode === 'sell') {
    $_SESSION['tenant_id'] = (int)$argv[2];
    $pid   = (int)$argv[3];
    $start = (float)$argv[4];
    while (microtime(true) < $start) { /* spin to align the race */ }
    $r = SaleModel::create(date('Y-m-d'), [['product_id' => $pid, 'quantity' => 1, 'unit_price' => 10]]);
    echo ($r['success'] ? 'OK' : 'NO') . "\n";
    exit;
}

if ($mode === 'check') {
    $t = (int)$argv[2]; $p = (int)$argv[3];
    $inv  = (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=?', [$p, $t]);
    $sold = (int)Database::fetchValue("SELECT COUNT(*) FROM sales WHERE tenant_id=? AND status='completed'", [$t]);
    $mov  = (float)Database::fetchValue("SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE tenant_id=? AND movement_type='sale'", [$t]);
    echo "inventory={$inv} completed_sales={$sold} sale_movement_sum={$mov}\n";
    exit;
}

if ($mode === 'cleanup') {
    $t = (int)$argv[2];
    foreach (['financial_ledger','sale_items','sales','stock_movements','inventory','products','categories'] as $tbl) {
        Database::query("DELETE FROM `{$tbl}` WHERE tenant_id=?", [$t]);
    }
    Database::query("DELETE FROM tenants WHERE id=?", [$t]);
    echo "cleaned {$t}\n";
    exit;
}
