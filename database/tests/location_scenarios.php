<?php
/**
 * Phase 4 multi-location scenario tests (FR-LOC).
 *
 * Derived-Main model: Main on-hand = product total − Σ other locations. Verifies transfers
 * rebalance locations without changing the product total, over-transfer is blocked, Σ
 * locations always equals the product total, and an SMB tenant is unaffected.
 *
 *   php database/tests/location_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  — {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $tier): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,'pro','override',?)",
        ["__LOC_TEST__ {$suffix}", "loc{$suffix}@bizlq.local", $tier]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeProduct(int $t, string $name, float $qty): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, "LocCat " . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,50,90,'pieces',0)", [$t, $c, $name]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}
function total(int $t, int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=?', [$p, $t]); }

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['stock_transfers','stock_by_location','locations','sale_cost_lots','financial_ledger',
                  'sale_items','sales','stock_movements','closing_stock_records','opening_stock_records',
                  'business_days','inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

// ── Enterprise tenant with a Main + a second location ─────────────────────────────
$T = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $T;
$pid = makeProduct($T, 'Widget', 100);
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Main Location', 1, 1)", [$T]);
$main = (int)Database::lastInsertId();
[$ok, $store] = LocationModel::create('Ikeja Store', 'Lagos');

echo "\n=== A: all stock starts at Main (derived), none at the new store ===\n";
check('Main has 100', abs(LocationModel::productQtyAt($pid, $main) - 100) < 0.001, 'main=' . LocationModel::productQtyAt($pid, $main));
check('Store has 0', abs(LocationModel::productQtyAt($pid, $store) - 0) < 0.001);

echo "\n=== B: transfer 30 Main → Store (product total unchanged) ===\n";
[$tok, $te] = TransferModel::transfer($pid, $main, $store, 30);
check('transfer ok', $tok, $te);
check('Main now 70', abs(LocationModel::productQtyAt($pid, $main) - 70) < 0.001, 'main=' . LocationModel::productQtyAt($pid, $main));
check('Store now 30', abs(LocationModel::productQtyAt($pid, $store) - 30) < 0.001, 'store=' . LocationModel::productQtyAt($pid, $store));
check('product total still 100', abs(total($T, $pid) - 100) < 0.001, 'total=' . total($T, $pid));
check('Σ locations == total', abs((LocationModel::productQtyAt($pid,$main)+LocationModel::productQtyAt($pid,$store)) - total($T,$pid)) < 0.001);

echo "\n=== C: cannot transfer more than a location holds ===\n";
[$bad, $bE] = TransferModel::transfer($pid, $store, $main, 999);
check('over-transfer from store blocked', $bad === false, $bE);
[$bad2] = TransferModel::transfer($pid, $main, $store, 999);
check('over-transfer from Main blocked', $bad2 === false);

echo "\n=== D: transfer back Store → Main restores ===\n";
TransferModel::transfer($pid, $store, $main, 30);
check('Store back to 0', abs(LocationModel::productQtyAt($pid, $store) - 0) < 0.001);
check('Main back to 100', abs(LocationModel::productQtyAt($pid, $main) - 100) < 0.001);

echo "\n=== E: a sale reduces Main automatically (no per-location write needed) ===\n";
// Move 40 to the store, then a sale of 10 reduces the product total → Main derived drops.
TransferModel::transfer($pid, $main, $store, 40); // Main 60, Store 40
BusinessDayModel::openDay();
SaleModel::create(date('Y-m-d'), [['product_id'=>$pid, 'quantity'=>10, 'unit_price'=>90]]);
check('product total now 90', abs(total($T, $pid) - 90) < 0.001, 'total=' . total($T, $pid));
check('Store unchanged at 40', abs(LocationModel::productQtyAt($pid, $store) - 40) < 0.001, 'store=' . LocationModel::productQtyAt($pid, $store));
check('Main derived now 50 (90 − 40)', abs(LocationModel::productQtyAt($pid, $main) - 50) < 0.001, 'main=' . LocationModel::productQtyAt($pid, $main));
check('Σ locations still == total', abs((LocationModel::productQtyAt($pid,$main)+LocationModel::productQtyAt($pid,$store)) - total($T,$pid)) < 0.001);

echo "\n=== F: SMB tenant unaffected (no locations, INV-1) ===\n";
$S = makeTenant('smb', 'smb');
$_SESSION['tenant_id'] = $S;
$sp = makeProduct($S, 'Gizmo', 20);
check('SMB has no locations', count(LocationModel::all($S)) === 0);
BusinessDayModel::openDay();
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$sp, 'quantity'=>5, 'unit_price'=>90]]);
check('SMB sale works normally', $r['success'] === true, $r['error'] ?? '');
check('SMB stock = 15', abs(total($S, $sp) - 15) < 0.001);
check('SMB wrote no stock_by_location', (int)Database::fetchValue('SELECT COUNT(*) FROM stock_by_location WHERE tenant_id=?', [$S]) === 0);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
