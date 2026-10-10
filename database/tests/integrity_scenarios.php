<?php
/**
 * Phase 0.1 reconciliation-integrity scenario tests (FR-RECON-01..09).
 *
 * Drives the REAL models against an isolated, disposable test tenant in ims_db and
 * asserts the CORRECT post-fix behaviour. Written test-first: run it before the fixes
 * to document the gaps, re-run after each step to watch scenarios go green.
 *
 *   php database/tests/integrity_scenarios.php
 *
 * The test tenant and all its rows are hard-deleted on exit (even on fatal error).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$TODAY = date('Y-m-d');
$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results;
    $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

// ── Isolated test tenant ────────────────────────────────────────────────────────
Database::query(
    "INSERT INTO tenants (business_name, email, plan, plan_source) VALUES ('__INTEGRITY_TEST__','itest@bizlq.local','free','none')"
);
$TENANT = (int)Database::lastInsertId();
$_SESSION['tenant_id'] = $TENANT;

// Clean up everything for this tenant on exit, in FK-safe order.
register_shutdown_function(function () use ($TENANT) {
    foreach ([
        'financial_ledger','sale_items','sales','stock_movements','closing_stock_records',
        'opening_stock_records','business_days','expenses','inventory','products','categories','tenants'
    ] as $t) {
        $col = $t === 'tenants' ? 'id' : 'tenant_id';
        try { Database::query("DELETE FROM `{$t}` WHERE `{$col}` = ?", [$TENANT]); } catch (Throwable $e) {}
    }
    fwrite(STDOUT, "\nCleaned up test tenant #{$TENANT}.\n");
});

// Helpers to set up catalog rows directly (setup, not under test).
function makeProduct(int $tenant, string $name, float $cost, float $price, float $qty): int {
    Database::query(
        "INSERT INTO categories (tenant_id, name) VALUES (?, ?)",
        [$tenant, 'ITest Cat ' . $name]
    );
    $catId = (int)Database::lastInsertId();
    Database::query(
        "INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level)
         VALUES (?,?,?,?,?, 'pieces', 0)",
        [$tenant, $catId, $name, $cost, $price]
    );
    $pid = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$tenant, $pid, $qty]);
    return $pid;
}
function onHand(int $tenant, int $pid): float {
    return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=?', [$pid, $tenant]);
}
function movementSum(int $tenant, int $pid): float {
    return (float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE product_id=? AND tenant_id=?', [$pid, $tenant]);
}

echo "\n=== Scenario A: opening posts the counted quantity (FR-RECON-01) ===\n";
// Start with inventory=10; operator counts 8 at open. Inventory must become 8.
$pA = makeProduct($TENANT, 'A-Widget', 100, 150, 10);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pA, 'quantity' => 8, 'suggested_qty' => 10,
    'reason' => 'Counting Error', 'custom_note' => 'counted 8', 'notes' => '',
]]);
BusinessDayModel::openDay();
check('inventory equals opening count (8)', abs(onHand($TENANT, $pA) - 8) < 0.001, 'on-hand=' . onHand($TENANT, $pA));

echo "\n=== Scenario B: perpetual invariant on-hand == SUM(movements) (FR-RECON-08) ===\n";
// Product born under the new code (start 0), only delta movements should apply.
$pB = makeProduct($TENANT, 'B-Gadget', 50, 90, 0);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pB, 'quantity' => 20, 'suggested_qty' => 0,
    'reason' => 'Counting Error', 'custom_note' => 'initial count', 'notes' => '',
]]);
SaleModel::create($TODAY, [['product_id' => $pB, 'quantity' => 5, 'unit_price' => 90]]);
InventoryModel::adjust($pB, -2, 'spoilage');
check('on-hand == SUM(movements) for B', abs(onHand($TENANT, $pB) - movementSum($TENANT, $pB)) < 0.001,
    'on-hand=' . onHand($TENANT, $pB) . ' sum=' . movementSum($TENANT, $pB));

echo "\n=== Scenario C: expected is adjustment-aware (FR-RECON-02) ===\n";
// Open 30, sell 4, adjust -3 (spoilage). Expected should be 30-4-3 = 23.
$pC = makeProduct($TENANT, 'C-Thing', 10, 20, 0);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pC, 'quantity' => 30, 'suggested_qty' => 0,
    'reason' => 'Counting Error', 'custom_note' => 'initial', 'notes' => '',
]]);
SaleModel::create($TODAY, [['product_id' => $pC, 'quantity' => 4, 'unit_price' => 20]]);
InventoryModel::adjust($pC, -3, 'spoilage');
$rowsC = ClosingStockModel::getForDate($TODAY, $TENANT);
$expC = null;
foreach ($rowsC as $r) { if ((int)$r['product_id'] === $pC) { $expC = (float)$r['expected_qty']; } }
check('expected = opening - sold + adjustments (23)', $expC !== null && abs($expC - 23) < 0.001, 'expected=' . var_export($expC, true));

echo "\n=== Scenario C2: stock added before the day opened is not counted twice ===\n";
// A product is created with 20 in stock, then the day opens and 20 is counted, then 13 are sold. Expected is 7.
$pC2 = makeProduct($TENANT, 'C2-Frame', 10, 20, 0);
InventoryModel::adjust($pC2, 20, 'Initial stock on product creation');
Database::query("UPDATE stock_movements SET created_at = NOW() - INTERVAL 5 MINUTE WHERE product_id = ? AND tenant_id = ?", [$pC2, $TENANT]);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pC2, 'quantity' => 20, 'suggested_qty' => 20,
    'reason' => '', 'custom_note' => '', 'notes' => '',
]]);
SaleModel::create($TODAY, [['product_id' => $pC2, 'quantity' => 13, 'unit_price' => 20]]);
$expC2 = null; foreach (ClosingStockModel::getForDate($TODAY, $TENANT) as $r) { if ((int)$r['product_id'] === $pC2) { $expC2 = (float)$r['expected_qty']; } }
check('expected is 7 (20 opening - 13 sold), not 27', $expC2 !== null && abs($expC2 - 7) < 0.001, 'expected=' . var_export($expC2, true));
check('expected equals what is actually on hand', abs($expC2 - onHand($TENANT, $pC2)) < 0.001, 'on-hand=' . onHand($TENANT, $pC2));
InventoryModel::adjust($pC2, 5, 'delivery');
$expC2b = null; foreach (ClosingStockModel::getForDate($TODAY, $TENANT) as $r) { if ((int)$r['product_id'] === $pC2) { $expC2b = (float)$r['expected_qty']; } }
check('an adjustment made after opening still counts (12)', $expC2b !== null && abs($expC2b - 12) < 0.001, 'expected=' . var_export($expC2b, true));

echo "\n=== Scenario D: void posts reversing entries, never deletes ledger (FR-RECON-08) ===\n";
$pD = makeProduct($TENANT, 'D-Item', 40, 70, 0);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pD, 'quantity' => 15, 'suggested_qty' => 0,
    'reason' => 'Counting Error', 'custom_note' => 'initial', 'notes' => '',
]]);
$saleD = SaleModel::create($TODAY, [['product_id' => $pD, 'quantity' => 6, 'unit_price' => 70]]);
$saleDId = $saleD['sale_id'] ?? 0;
$ledgerBefore = (int)Database::fetchValue("SELECT COUNT(*) FROM financial_ledger WHERE reference_id=? AND reference_type='sale' AND tenant_id=?", [$saleDId, $TENANT]);
SaleModel::void($saleDId);
$ledgerAfter = (int)Database::fetchValue("SELECT COUNT(*) FROM financial_ledger WHERE reference_id=? AND reference_type='sale' AND tenant_id=?", [$saleDId, $TENANT]);
$ledgerNet   = (float)Database::fetchValue("SELECT COALESCE(SUM(CASE WHEN type='revenue' THEN amount ELSE 0 END),0) FROM financial_ledger WHERE reference_id=? AND reference_type='sale' AND tenant_id=?", [$saleDId, $TENANT]);
check('ledger rows retained after void (not deleted)', $ledgerAfter >= $ledgerBefore && $ledgerAfter > 0, "before={$ledgerBefore} after={$ledgerAfter}");
check('void nets revenue to zero (reversing entry)', abs($ledgerNet) < 0.001, "net revenue={$ledgerNet}");
check('inventory restored after void (15)', abs(onHand($TENANT, $pD) - 15) < 0.001, 'on-hand=' . onHand($TENANT, $pD));

echo "\n=== Scenario E: void blocked after the day is closed (FR-RECON-03) ===\n";
$pE = makeProduct($TENANT, 'E-Unit', 40, 70, 0);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pE, 'quantity' => 12, 'suggested_qty' => 0,
    'reason' => 'Counting Error', 'custom_note' => 'initial', 'notes' => '',
]]);
$saleE   = SaleModel::create($TODAY, [['product_id' => $pE, 'quantity' => 3, 'unit_price' => 70]]);
$saleEId = $saleE['sale_id'] ?? 0;
// Close the day (physical == expected 9).
$rowsE = ClosingStockModel::getForDate($TODAY, $TENANT);
$entriesE = [];
foreach ($rowsE as $r) {
    $entriesE[] = ['product_id' => (int)$r['product_id'], 'physical_quantity' => (float)$r['expected_qty'],
                   'expected_quantity' => (float)$r['expected_qty'], 'notes' => '', 'reason' => '', 'custom_note' => ''];
}
ClosingStockModel::saveBulk($TODAY, $entriesE);
BusinessDayModel::closeDay();
$voidE = SaleModel::void($saleEId);
check('void refused once day closed', empty($voidE['success']), 'result=' . json_encode($voidE));

echo "\n=== Scenario F: backdated sale into a closed/other day rejected (FR-RECON-04) ===\n";
// Day is closed now; also try an explicitly past date.
$pF = makeProduct($TENANT, 'F-Part', 40, 70, 100);
$past = date('Y-m-d', strtotime('-3 days'));
$saleF = SaleModel::create($past, [['product_id' => $pF, 'quantity' => 1, 'unit_price' => 70]]);
check('sale with a non-today date rejected', empty($saleF['success']), 'result=' . json_encode($saleF));

echo "\n=== Scenario G: cycle count posts a delta and feeds expected (FR-RECON-09) ===\n";
$pG = makeProduct($TENANT, 'G-Stock', 10, 20, 0);
OpeningStockModel::saveBulk($TODAY, [[
    'product_id' => $pG, 'quantity' => 50, 'suggested_qty' => 0,
    'reason' => 'Counting Error', 'custom_note' => 'initial', 'notes' => '',
]]);
BusinessDayModel::openDay(); // reopen (day was closed in E) so this scenario is realistic
CycleCountModel::record([['product_id' => $pG, 'counted' => 47, 'note' => 'found 3 damaged']], $TENANT);
$ccMove = (float)Database::fetchValue("SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE product_id=? AND tenant_id=? AND movement_type='cycle_count'", [$pG, $TENANT]);
check('cycle count on-hand corrected to 47', abs(onHand($TENANT, $pG) - 47) < 0.001, 'on-hand=' . onHand($TENANT, $pG));
check('cycle_count movement is the delta (-3)', abs($ccMove + 3) < 0.001, 'cycle_count sum=' . $ccMove);
check('on-hand == SUM(movements) for G', abs(onHand($TENANT, $pG) - movementSum($TENANT, $pG)) < 0.001,
    'on-hand=' . onHand($TENANT, $pG) . ' sum=' . movementSum($TENANT, $pG));
$rowsG = ClosingStockModel::getForDate($TODAY, $TENANT);
$expG = null;
foreach ($rowsG as $r) { if ((int)$r['product_id'] === $pG) { $expG = (float)$r['expected_qty']; } }
check('expected includes cycle-count adjustment (47)', $expG !== null && abs($expG - 47) < 0.001, 'expected=' . var_export($expG, true));

echo "\n=== Scenario H: product creation logs initial stock as a delta (FR-RECON-08) ===\n";
Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$TENANT, 'HCat_' . $TENANT]);
$hCat = (int)Database::lastInsertId();
$pH = ProductModel::create([
    'category_id' => $hCat, 'name' => 'H-New', 'cost_price' => 5, 'selling_price' => 9,
    'unit' => 'pieces', 'reorder_level' => 0, 'initial_quantity' => 12,
]);
check('new product on-hand == SUM(movements) (12)',
    abs(onHand($TENANT, $pH) - 12) < 0.001 && abs(movementSum($TENANT, $pH) - 12) < 0.001,
    'on-hand=' . onHand($TENANT, $pH) . ' sum=' . movementSum($TENANT, $pH));

echo "\n=== Scenario I: expense edit/delete are append-only in the ledger (FR-RECON-08) ===\n";
$eId = ExpenseModel::create('Rent', 100, $TODAY, 'office');
ExpenseModel::update($eId, 'Rent', 150, $TODAY, 'office bigger');
$netEdit  = (float)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE reference_id=? AND reference_type='expense' AND tenant_id=?", [$eId, $TENANT]);
$rowsEdit = (int)Database::fetchValue("SELECT COUNT(*) FROM financial_ledger WHERE reference_id=? AND reference_type='expense' AND tenant_id=?", [$eId, $TENANT]);
check('expense edit nets to new amount (150) via contra', abs($netEdit - 150) < 0.001, "net={$netEdit}");
check('expense edit appends rows, not mutates (>=3)', $rowsEdit >= 3, "rows={$rowsEdit}");
ExpenseModel::delete($eId);
$netDel = (float)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE reference_id=? AND reference_type='expense' AND tenant_id=?", [$eId, $TENANT]);
check('expense delete nets ledger to zero', abs($netDel) < 0.001, "net={$netDel}");

// ── Summary ─────────────────────────────────────────────────────────────────────
$pass = count(array_filter($results, fn($r) => $r['ok']));
$tot  = count($results);
echo "\n=== SUMMARY: {$pass}/{$tot} checks passed ===\n";
exit($pass === $tot ? 0 : 1);
