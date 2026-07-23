<?php
/**
 * Phase 3 purchasing scenario tests (FR-PUR).
 *
 * Drives the real Supplier/PurchaseOrder/CostLot models + SaleModel against a disposable
 * Enterprise tenant: PO lifecycle, GRN receiving posts typed idempotent stock-in + cost lots,
 * partial receipts, and FIFO COGS on sale (with void restoring lots). Also asserts an SMB
 * tenant's sale is unaffected (static cost).
 *
 *   php database/tests/purchasing_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$TODAY = date('Y-m-d');
$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $tier): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,'pro','override',?)",
        ["__PUR_TEST__ {$suffix}", "pur{$suffix}@bizlq.local", $tier]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeProduct(int $t, string $name, float $cost, float $price, float $qty): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, "PurCat {$name} " . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)",
        [$t, $c, $name, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}
function onHand(int $t, int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=?', [$p, $t]); }

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['sale_cost_lots','cost_lots','grn_lines','goods_receipts','po_lines','purchase_orders','suppliers',
                  'financial_ledger','sale_items','sales','stock_movements','closing_stock_records',
                  'opening_stock_records','business_days','inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

// ── Enterprise tenant ─────────────────────────────────────────────────────────────
$T = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $T;
$pid = makeProduct($T, 'Widget', 100, 250, 0); // start at 0 stock, no lots

echo "\n=== A: PO create → send → receive posts typed stock-in + cost lot (FR-PUR-02/03/04) ===\n";
[$sok, $sup] = SupplierModel::create(['name' => 'Acme Supplies']);
[$ok, $poId] = PurchaseOrderModel::create($sup, 'first order', null, [['product_id'=>$pid,'quantity'=>10,'unit_cost'=>100]]);
check('PO created', $ok, is_string($poId) ? $poId : '');
PurchaseOrderModel::setStatus($poId, 'sent');
[$rok, $grn] = PurchaseOrderModel::receive($poId, [/* filled below */]);
// receive needs po_line ids:
$lines = PurchaseOrderModel::lines($poId);
[$rok, $grn] = PurchaseOrderModel::receive($poId, [(int)$lines[0]['id'] => 6]); // partial
check('partial receipt ok', $rok, is_string($grn) ? $grn : '');
check('stock increased by 6', abs(onHand($T, $pid) - 6) < 0.001, 'on-hand=' . onHand($T, $pid));
$mv = (int)Database::fetchValue("SELECT COUNT(*) FROM stock_movements WHERE tenant_id=? AND product_id=? AND movement_type='purchase'", [$T, $pid]);
check('typed purchase movement posted', $mv === 1, "count={$mv}");
$lotQty = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity_remaining),0) FROM cost_lots WHERE tenant_id=? AND product_id=?', [$T, $pid]);
check('cost lot of 6 created', abs($lotQty - 6) < 0.001, "lot_remaining={$lotQty}");
$po = PurchaseOrderModel::find($poId);
check('PO now partial', $po['status'] === 'partial', $po['status']);

echo "\n=== B: cannot over-receive a line (FR-PUR-06 guard) ===\n";
[$bad, $bE] = PurchaseOrderModel::receive($poId, [(int)$lines[0]['id'] => 99]);
check('over-receipt rejected', $bad === false, $bE);

echo "\n=== C: receive the rest → PO fully received ===\n";
PurchaseOrderModel::receive($poId, [(int)$lines[0]['id'] => 4]);
$po = PurchaseOrderModel::find($poId);
check('PO received', $po['status'] === 'received', $po['status']);
check('stock now 10', abs(onHand($T, $pid) - 10) < 0.001, 'on-hand=' . onHand($T, $pid));

echo "\n=== D: FIFO COGS - second lot at higher cost, sale eats oldest first (FR-PUR-05) ===\n";
// Add a second PO/lot at unit cost 150.
[$ok, $po2] = PurchaseOrderModel::create($sup, 'second', null, [['product_id'=>$pid,'quantity'=>10,'unit_cost'=>150]]);
$l2 = PurchaseOrderModel::lines($po2);
PurchaseOrderModel::receive($po2, [(int)$l2[0]['id'] => 10]); // now 10 @100 + 10 @150 = 20 units
BusinessDayModel::openDay();
$sale = SaleModel::create($TODAY, [['product_id'=>$pid, 'quantity'=>12, 'unit_price'=>250]]);
check('sale created', $sale['success'] === true, $sale['error'] ?? '');
// 12 units FIFO = 10@100 + 2@150 = 1000 + 300 = 1300 COGS.
$cogs = (float)Database::fetchValue('SELECT cogs FROM sales WHERE id=?', [$sale['sale_id']]);
check('FIFO COGS = 1300', abs($cogs - 1300) < 0.001, "cogs={$cogs}");
$remain = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity_remaining),0) FROM cost_lots WHERE tenant_id=? AND product_id=?', [$T, $pid]);
check('lots remaining = 8', abs($remain - 8) < 0.001, "remaining={$remain}");

echo "\n=== E: void restores consumed lots (FR-PUR-05) ===\n";
SaleModel::void($sale['sale_id']);
$remain2 = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity_remaining),0) FROM cost_lots WHERE tenant_id=? AND product_id=?', [$T, $pid]);
check('lots restored to 20', abs($remain2 - 20) < 0.001, "remaining={$remain2}");
$alloc = (int)Database::fetchValue('SELECT COUNT(*) FROM sale_cost_lots WHERE sale_id=?', [$sale['sale_id']]);
check('allocations cleared', $alloc === 0, "allocs={$alloc}");

echo "\n=== F: SMB tenant sale uses static cost (INV-1, unaffected) ===\n";
$S = makeTenant('smb', 'smb');
$_SESSION['tenant_id'] = $S;
$sp = makeProduct($S, 'Gizmo', 40, 90, 50);
BusinessDayModel::openDay();
$ssale = SaleModel::create($TODAY, [['product_id'=>$sp, 'quantity'=>5, 'unit_price'=>90]]);
$scogs = (float)Database::fetchValue('SELECT cogs FROM sales WHERE id=?', [$ssale['sale_id']]);
check('SMB COGS = static 5×40 = 200', abs($scogs - 200) < 0.001, "cogs={$scogs}");
check('SMB created no cost lots', (int)Database::fetchValue('SELECT COUNT(*) FROM cost_lots WHERE tenant_id=?', [$S]) === 0);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
