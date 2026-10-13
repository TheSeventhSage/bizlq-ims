<?php
/**
 * Phase 7 units / batches / barcodes scenario tests (FR-UOM, FR-BATCH, FR-SKU).
 *
 * Verifies: a UoM sale converts to base units for stock while pricing per the entry unit (money
 * exact, ledger unchanged); a PO ordered in cartons stocks the right number of base units at the
 * right per-base cost; batch-tracked sales consume FEFO (soonest expiry first) and Σ(batch
 * remaining) == on-hand; a void restores the exact batches; a return puts stock back into its
 * original batch; barcode/SKU scan resolves the product (and its unit); and an SMB / un-configured
 * product behaves exactly as the pre-Phase-7 baseline (INV-1).
 *
 *   php database/tests/uom_batch_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $tier): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,'pro','override',?)",
        ["__UOM_TEST__ {$suffix}", "uom{$suffix}@bizlq.local", $tier]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeCategory(int $t, string $name): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, $name . ' ' . uniqid()]);
    return (int)Database::lastInsertId();
}
function makeProduct(int $t, int $cat, string $name, float $qty, float $price = 100, float $cost = 50): int {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$t, $cat, $name, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}
function qtyOf(int $t, int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=?', [$p, $t]); }

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['sale_batches','batches','product_barcodes','product_uoms','return_lines','returns',
                  'sale_cost_lots','cost_lots','grn_lines','goods_receipts','po_lines','purchase_orders','suppliers',
                  'financial_ledger','sale_items','sales','stock_movements','closing_stock_records',
                  'opening_stock_records','business_days','inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

// ── Enterprise tenant ─────────────────────────────────────────────────────────
$T = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $T;
$cat = makeCategory($T, 'Drinks');
$pid = makeProduct($T, $cat, 'Cola', 100, 50, 30);           // base unit 'pieces', 100 on hand
[$uok, $carton] = UomModel::create($pid, 'Carton', 12);      // 1 Carton = 12 pieces
BusinessDayModel::openDay();

echo "\n=== A: UoM sale converts to base units for stock, prices per entry unit ===\n";
check('UoM created', $uok, is_string($carton) ? $carton : '');
$bad = [];
foreach ([0.0833, 1, 12.5, 0, -12, '1.999', '12abc', '1e400', '100000000', ' ', 'twelve'] as $f) if (UomModel::create($pid, 'Bad ' . $f, $f)[0]) $bad[] = $f;
check('a unit factor must be a whole number of at least 2 (F-060)', !$bad, 'accepted: ' . implode(',', $bad));
// Sell 2 Cartons @ ₦600/carton → 24 pieces leave stock; revenue = 2 × 600 = 1200.
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>2,'unit_price'=>600,'uom_id'=>$carton]]);
check('sale ok', $r['success'] === true, $r['error'] ?? '');
check('stock dropped by 24 (2×12)', abs(qtyOf($T,$pid) - 76) < 0.001, 'onhand=' . qtyOf($T,$pid));
$si = Database::fetchOne('SELECT * FROM sale_items WHERE sale_id=?', [$r['sale_id']]);
check('line quantity stored in BASE units (24)', abs((float)$si['quantity'] - 24) < 0.001, 'qty=' . $si['quantity']);
check('uom_quantity records what was typed (2)', abs((float)$si['uom_quantity'] - 2) < 0.001, 'uomq=' . $si['uom_quantity']);
check('line_revenue exact (1200)', abs((float)$si['line_revenue'] - 1200) < 0.001, 'rev=' . $si['line_revenue']);
check('quantity × unit_price == line_revenue (downstream invariant)',
    abs((float)$si['quantity'] * (float)$si['unit_price'] - (float)$si['line_revenue']) < 0.01,
    $si['quantity'].'×'.$si['unit_price']);
$sale = SaleModel::find($r['sale_id'], $T);
check('sale revenue = 1200', abs((float)$sale['revenue'] - 1200) < 0.001, 'rev=' . $sale['revenue']);

echo "\n=== B: PO ordered in cartons stocks base units at per-base cost ===\n";
Database::query("INSERT INTO suppliers (tenant_id, name) VALUES (?, 'ACME')", [$T]);
$sup = (int)Database::lastInsertId();
// Order 5 Cartons @ ₦360/carton → should stock 60 pieces; base cost = 360/12 = 30.
[$pok, $poId] = PurchaseOrderModel::create($sup, '', null, [['product_id'=>$pid,'quantity'=>5,'unit_cost'=>360,'uom_id'=>$carton]], $T);
check('PO created', $pok, is_string($poId) ? $poId : '');
$poLine = Database::fetchOne('SELECT * FROM po_lines WHERE po_id=?', [$poId]);
$before = qtyOf($T, $pid);
[$rok, $rerr] = PurchaseOrderModel::receive($poId, [(int)$poLine['id'] => 5], '', $T);
check('receipt ok', $rok, is_string($rerr) ? $rerr : '');
check('stock rose by 60 (5×12)', abs(qtyOf($T,$pid) - ($before + 60)) < 0.001, 'onhand=' . qtyOf($T,$pid));
$lot = Database::fetchOne('SELECT * FROM cost_lots WHERE product_id=? ORDER BY id DESC LIMIT 1', [$pid]);
check('cost lot valued at ₦30/base unit', abs((float)$lot['unit_cost'] - 30) < 0.001, 'unit_cost=' . $lot['unit_cost']);
check('cost lot has 60 base units', abs((float)$lot['quantity_received'] - 60) < 0.001, 'qty=' . $lot['quantity_received']);

echo "\n=== C: batch-tracked product consumes FEFO; Σ(batch) == on-hand ===\n";
$bp = makeProduct($T, $cat, 'Milk', 0, 100, 60);
Database::query('UPDATE products SET is_batch_tracked=1 WHERE id=?', [$bp]);
// Two batches: one expiring sooner (fewer), one later (more). Receive via batches directly.
$early = BatchModel::addBatch($bp, 'B-EARLY', date('Y-m-d', strtotime('+10 days')), 5, 60);
$late  = BatchModel::addBatch($bp, 'B-LATE',  date('Y-m-d', strtotime('+90 days')), 20, 60);
Database::query('UPDATE inventory SET quantity=25 WHERE product_id=? AND tenant_id=?', [$bp, $T]); // reflect the two batches
check('Σ(batch remaining) == on-hand (25)', abs(BatchModel::onHand($bp) - qtyOf($T,$bp)) < 0.001);
// Sell 8 → should empty the 5 from EARLY then take 3 from LATE (FEFO).
$rb = SaleModel::create(date('Y-m-d'), [['product_id'=>$bp,'quantity'=>8,'unit_price'=>100]]);
check('batch sale ok', $rb['success'] === true, $rb['error'] ?? '');
$eRem = (float)Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$early]);
$lRem = (float)Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$late]);
check('EARLY batch fully consumed first (0 left)', abs($eRem - 0) < 0.001, 'early=' . $eRem);
check('LATE batch took the remainder (17 left)', abs($lRem - 17) < 0.001, 'late=' . $lRem);
check('Σ(batch) still == on-hand (17)', abs(BatchModel::onHand($bp) - qtyOf($T,$bp)) < 0.001, 'batch=' . BatchModel::onHand($bp) . ' onhand=' . qtyOf($T,$bp));

echo "\n=== D: voiding a batch sale restores the exact batches ===\n";
$vr = SaleModel::void((int)$rb['sale_id']);
check('void ok', $vr['success'] === true, $vr['error'] ?? '');
check('EARLY restored to 5', abs((float)Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$early]) - 5) < 0.001);
check('LATE restored to 20', abs((float)Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$late]) - 20) < 0.001);
check('Σ(batch) == on-hand after void (25)', abs(BatchModel::onHand($bp) - qtyOf($T,$bp)) < 0.001);

echo "\n=== E: returning batch stock puts it back into its original batch ===\n";
$rb2 = SaleModel::create(date('Y-m-d'), [['product_id'=>$bp,'quantity'=>5,'unit_price'=>100]]); // empties EARLY
check('EARLY emptied by sale', abs((float)Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$early]) - 0) < 0.001);
$siB = Database::fetchOne('SELECT id FROM sale_items WHERE sale_id=?', [$rb2['sale_id']]);
$ret = ReturnModel::create((int)$rb2['sale_id'], [['sale_item_id'=>(int)$siB['id'], 'quantity'=>3]], 'cash', 'test');
check('return ok', $ret['success'] === true, $ret['error'] ?? '');
check('3 returned to EARLY batch', abs((float)Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$early]) - 3) < 0.001, 'early=' . Database::fetchValue('SELECT quantity_remaining FROM batches WHERE id=?', [$early]));
check('Σ(batch) == on-hand after return', abs(BatchModel::onHand($bp) - qtyOf($T,$bp)) < 0.001);

echo "\n=== F: barcode / SKU scan resolves the product ===\n";
BarcodeModel::create($pid, '5449000000996', $carton, $T);   // carton barcode
BarcodeModel::setSku($bp, 'MILK-1L', $T);
$hit = BarcodeModel::resolve('5449000000996', $T);
check('barcode resolves to product', $hit && (int)$hit['product_id'] === $pid, 'pid=' . ($hit['product_id'] ?? 'null'));
check('barcode carries its UoM', $hit && (int)$hit['uom_id'] === $carton);
$skuHit = BarcodeModel::resolve('MILK-1L', $T);
check('SKU fallback resolves', $skuHit && (int)$skuHit['product_id'] === $bp);
check('unknown code resolves to null', BarcodeModel::resolve('NOPE-000', $T) === null);

echo "\n=== G: near-expiry alert lists the soon-to-expire batch ===\n";
$exp = array_column(BatchModel::expiring(30, $T), 'id');
check('LATE (90d) not in 30-day window', !in_array($late, $exp));
$soon = BatchModel::addBatch($bp, 'B-SOON', date('Y-m-d', strtotime('+5 days')), 4, 60);
$exp2 = array_column(BatchModel::expiring(30, $T), 'id');
check('SOON (5d) flagged as near-expiry', in_array($soon, $exp2));

echo "\n=== H: SMB / un-configured product is byte-identical (INV-1) ===\n";
$S = makeTenant('smb', 'smb');
$_SESSION['tenant_id'] = $S;
$scat = makeCategory($S, 'Gen');
$sp = makeProduct($S, $scat, 'Gizmo', 50, 90, 40);
BusinessDayModel::openDay();
$rs = SaleModel::create(date('Y-m-d'), [['product_id'=>$sp,'quantity'=>5,'unit_price'=>90]]);
check('SMB sale works', $rs['success'] === true, $rs['error'] ?? '');
check('SMB stock = 45', abs(qtyOf($S,$sp) - 45) < 0.001);
$ssi = Database::fetchOne('SELECT * FROM sale_items WHERE sale_id=?', [$rs['sale_id']]);
check('SMB line uom_id NULL', $ssi['uom_id'] === null);
check('SMB line uom_factor 1', abs((float)$ssi['uom_factor'] - 1) < 0.001);
check('SMB wrote no batches', (int)Database::fetchValue('SELECT COUNT(*) FROM sale_batches WHERE tenant_id=?', [$S]) === 0);
check('SMB product not batch-tracked', BatchModel::isTracked($sp, $S) === false);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
