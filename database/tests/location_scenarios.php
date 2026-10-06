<?php
/**
 * Phase 4 multi-location scenario tests (FR-LOC).
 *
 * Derived-Main model: Main on-hand = product total − Σ other locations. Verifies transfers
 * rebalance locations without changing the product total, over-transfer is blocked, Σ
 * locations always equals the product total, and an SMB tenant is unaffected. Sections G-O cover
 * per-location sales (FR-LOC-04): a sale, void, return, adjustment, count and cash-up each land at
 * their own location, availability is judged per location, and per-location ledger sums equal the
 * per-location quantities. Section O covers the in-transit state (FR-LOC-03): stock dispatched
 * is at no location until it is received or sent back.
 *
 *   php database/tests/location_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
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
        foreach (['return_lines','returns','cash_up_approvals','cash_ups','stock_transfers','stock_by_location','locations','sale_cost_lots','financial_ledger',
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

// ── Per-location sales (FR-LOC-04) ──────────────────────────────────────────────
$_SESSION['tenant_id'] = $T;
Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, 'LocCat2')", [$T]);
$cat2 = (int)Database::lastInsertId();
function stocked(int $T, int $cat, string $name, float $qty): int {   // stock posted through the ledger, so Σ movements == on-hand
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,5000,9000,'pieces',0)", [$T, $cat, $name]);
    $p = (int)Database::lastInsertId();
    Database::beginTransaction();
    InventoryModel::postMovement($p, $qty, 'adjustment', null, 'initial', $T);
    Database::commit();
    return $p;
}
function qAt(int $p, int $loc): float { return LocationModel::productQtyAt($p, $loc); }
function ledgerAt(int $T, int $p, ?int $loc): float {   // movements recorded at a location; NULL = Main
    return (float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE tenant_id=? AND product_id=? AND location_id <=> ?', [$T, $p, $loc]);
}
function sumLocs(int $p, int ...$locs): float { return array_sum(array_map(fn($l) => qAt($p, $l), $locs)); }

$P = stocked($T, $cat2, 'Located', 100);
TransferModel::transfer($P, $main, $store, 30);          // Main 70, Store 30

echo "\n=== G: a sale at the Store reduces the Store and the total, and leaves Main alone ===\n";
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>10, 'unit_price'=>9000]], '', ['location_id'=>$store]);
check('sale at the Store ok', $r['success'] === true, $r['error'] ?? '');
check('Store 30 → 20', abs(qAt($P, $store) - 20) < 0.001, 'store=' . qAt($P, $store));
check('Main unchanged at 70 (the old drift: it used to drop)', abs(qAt($P, $main) - 70) < 0.001, 'main=' . qAt($P, $main));
check('product total 100 → 90', abs(total($T, $P) - 90) < 0.001);
check('Σ locations == total', abs(sumLocs($P, $main, $store) - total($T, $P)) < 0.001);
check('the sale records where it happened', (int)SaleModel::find((int)$r['sale_id'])['location_id'] === $store);
$storeSale = (int)$r['sale_id'];

echo "\n=== H: a sale at Main (explicit or default) leaves the Store alone ===\n";
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>5, 'unit_price'=>9000]], '', ['location_id'=>$main]);
check('sale at Main ok', $r['success'] === true, $r['error'] ?? '');
$r2 = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>5, 'unit_price'=>9000]]);   // no location: Main
check('sale with no location ok', $r2['success'] === true, $r2['error'] ?? '');
check('Main 70 → 60', abs(qAt($P, $main) - 60) < 0.001, 'main=' . qAt($P, $main));
check('Store still 20', abs(qAt($P, $store) - 20) < 0.001);
check('Σ locations == total', abs(sumLocs($P, $main, $store) - total($T, $P)) < 0.001);

echo "\n=== I: availability is judged per location, not by the product total ===\n";
$bad = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>25, 'unit_price'=>9000]], '', ['location_id'=>$store]);
check('selling 25 at the Store (holds 20) is refused although the total is 80', $bad['success'] === false && stripos($bad['error'], 'Ikeja Store') !== false, $bad['error'] ?? '');
$bad = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>65, 'unit_price'=>9000]]);
check('selling 65 at Main (holds 60) is refused although the total is 80', $bad['success'] === false, $bad['error'] ?? '');
check('a refused sale changed nothing', abs(qAt($P, $main) - 60) < 0.001 && abs(qAt($P, $store) - 20) < 0.001 && abs(total($T, $P) - 80) < 0.001);
$inactive = LocationModel::create('Closed Shop', null)[1];
Database::query('UPDATE locations SET is_active=0 WHERE id=?', [$inactive]);
$bad = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>1, 'unit_price'=>9000]], '', ['location_id'=>$inactive]);
check('a sale at an inactive location is refused', $bad['success'] === false, $bad['error'] ?? '');

echo "\n=== J: void and return restore stock to the location the sale came from ===\n";
$v = SaleModel::void($storeSale);
check('void ok', $v['success'] === true, $v['error'] ?? '');
check('Store back to 30 (not Main)', abs(qAt($P, $store) - 30) < 0.001 && abs(qAt($P, $main) - 60) < 0.001, 'store=' . qAt($P, $store) . ' main=' . qAt($P, $main));
$rs = SaleModel::create(date('Y-m-d'), [['product_id'=>$P, 'quantity'=>6, 'unit_price'=>9000]], '', ['location_id'=>$store]);
$line = SaleModel::items((int)$rs['sale_id'])[0];
$ret = ReturnModel::create((int)$rs['sale_id'], [['sale_item_id'=>(int)$line['id'], 'quantity'=>2]], 'cash');
check('return ok', $ret['success'] === true, $ret['error'] ?? '');
check('the 2 returned units went back to the Store', abs(qAt($P, $store) - 26) < 0.001, 'store=' . qAt($P, $store));
check('Σ locations == total', abs(sumLocs($P, $main, $store) - total($T, $P)) < 0.001);

echo "\n=== K: the ledger can be summed per location and matches the quantities ===\n";
check('Store ledger == Store quantity', abs(ledgerAt($T, $P, $store) - qAt($P, $store)) < 0.001, 'ledger=' . ledgerAt($T, $P, $store) . ' qty=' . qAt($P, $store));
check('Main ledger == Main quantity', abs(ledgerAt($T, $P, null) - qAt($P, $main)) < 0.001, 'ledger=' . ledgerAt($T, $P, null) . ' qty=' . qAt($P, $main));
check('total ledger == on-hand (the integrity invariant still holds)',
    abs((float)Database::fetchValue('SELECT SUM(quantity) FROM stock_movements WHERE tenant_id=? AND product_id=?', [$T, $P]) - total($T, $P)) < 0.001);

echo "\n=== L: a transfer writes a paired ledger entry that nets to zero ===\n";
$before = total($T, $P);
$tr = TransferModel::transfer($P, $store, $main, 4);
$pair = Database::fetchAll("SELECT location_id, quantity FROM stock_movements WHERE tenant_id=? AND product_id=? AND movement_type='transfer' ORDER BY id DESC LIMIT 2", [$T, $P]);
check('transfer ok', $tr[0] === true, $tr[1] ?? '');
check('two ledger rows, -4 at the Store and +4 at Main', count($pair) === 2 && abs(array_sum(array_column($pair, 'quantity'))) < 0.001);
check('the product total did not move', abs(total($T, $P) - $before) < 0.001);
check('ledgers still match after the transfer', abs(ledgerAt($T, $P, $store) - qAt($P, $store)) < 0.001 && abs(ledgerAt($T, $P, null) - qAt($P, $main)) < 0.001);

echo "\n=== M: adjustments and cycle counts at a location touch only that location ===\n";
$mainBefore = qAt($P, $main); $storeBefore = qAt($P, $store);
check('adjust -3 at the Store', InventoryModel::adjust($P, -3, 'breakage', $store) === true);
check('Store -3, Main untouched', abs(qAt($P, $store) - ($storeBefore - 3)) < 0.001 && abs(qAt($P, $main) - $mainBefore) < 0.001);
check('adjusting the Store below zero is refused', InventoryModel::adjust($P, -9999, 'too much', $store) === false);
$n = CycleCountModel::record([['product_id'=>$P, 'counted'=>qAt($P, $store) + 5, 'note'=>'found 5']], $T, $store);
check('a cycle count at the Store posts the difference to the Store', $n === 1 && abs(qAt($P, $store) - ($storeBefore + 2)) < 0.001 && abs(qAt($P, $main) - $mainBefore) < 0.001);
$listed = CycleCountModel::products($T, $store);
$row = array_values(array_filter($listed, fn($x) => (int)$x['product_id'] === $P))[0];
check('the count sheet shows the Store figure, not the total', abs((float)$row['current_quantity'] - qAt($P, $store)) < 0.001);
CycleCountModel::record([['product_id'=>$P, 'counted'=>qAt($P, $main) - 2, 'note'=>'main short']], $T, $main);
check('counting Main moves only Main (the derived remainder)', abs(qAt($P, $main) - ($mainBefore - 2)) < 0.001 && abs(qAt($P, $store) - ($storeBefore + 2)) < 0.001);
check('Σ locations == total after all of it', abs(sumLocs($P, $main, $store) - total($T, $P)) < 0.001);
check('both ledgers still match their quantities', abs(ledgerAt($T, $P, $store) - qAt($P, $store)) < 0.001 && abs(ledgerAt($T, $P, null) - qAt($P, $main)) < 0.001);

echo "\n=== N: cash-up scopes to a location ===\n";
$cpid = stocked($T, $cat2, 'Cash item', 200);
TransferModel::transfer($cpid, $main, $store, 100);
$d = date('Y-m-d');
SaleModel::create($d, [['product_id'=>$cpid, 'quantity'=>3, 'unit_price'=>10000]], '', ['location_id'=>$store]);   // 30000 at the Store
SaleModel::create($d, [['product_id'=>$cpid, 'quantity'=>2, 'unit_price'=>10000]]);                                   // 20000 at Main
$all = CashUpModel::expectedCash($d, $T)['expected'];
$st  = CashUpModel::expectedCash($d, $T, $store)['expected'];
$mn  = CashUpModel::expectedCash($d, $T, $main)['expected'];
$cashAt = fn(string $where, array $p) => (int)Database::fetchValue("SELECT COALESCE(SUM(gross_total),0) FROM sales WHERE tenant_id=? AND status='completed' AND payment_type='cash' AND sale_date=? AND {$where}", array_merge([$T, $d], $p));
$storeCash = $cashAt('location_id = ?', [$store]);
$mainCash  = $cashAt('(location_id IS NULL OR location_id = ?)', [$main]);
$refundsAt = fn(string $where, array $p) => (int)Database::fetchValue("SELECT COALESCE(SUM(r.refund_gross),0) FROM `returns` r JOIN sales s ON s.id = r.sale_id WHERE r.tenant_id=? AND r.refund_method='cash' AND r.return_date=? AND {$where}", array_merge([$T, $d], $p));
$storeRefunds = $refundsAt('s.location_id = ?', [$store]);   // the 2-unit return in section J
check('the Store drawer is its cash sales less its cash refunds', $st === $storeCash - $storeRefunds && $storeCash >= 30000 && $storeRefunds > 0, "store={$st} sales={$storeCash} refunds={$storeRefunds}");
check('the Main drawer is its cash sales (Main or no location) less its refunds', $mn === $mainCash - $refundsAt('(s.location_id IS NULL OR s.location_id = ?)', [$main]), "main={$mn} sales={$mainCash}");
check('Store + Main drawers add up to the tenant-wide figure', $st + $mn === $all, "{$st} + {$mn} vs {$all}");
[$cok, $cu] = CashUpModel::open($d, 'store-shift', $store, $T);
check('a cash-up opened for the Store expects the Store figure', (int)$cu['expected_cash'] === $st && (int)$cu['location_id'] === $store);
CashUpModel::recordCount((int)$cu['id'], $st - 500, 'short', $T);
check('its variance is against the Store figure', (int)CashUpModel::find((int)$cu['id'], $T)['variance'] === -500);

echo "\n=== O: in-transit transfers (FR-LOC-03) ===\n";
$TP = stocked($T, $cat2, 'Transit item', 50);        // all 50 at Main
$transit = fn() => LocationModel::inTransitQty($TP);
[$dok, $tid] = TransferModel::dispatch($TP, $main, $store, 12, 'to the shop');
check('dispatch ok', $dok === true, is_string($tid) ? $tid : '');
check('Main drops by 12 at once (the stock has left)', abs(qAt($TP, $main) - 38) < 0.001, 'main=' . qAt($TP, $main));
check('the Store has not got it yet', abs(qAt($TP, $store)) < 0.001);
check('12 are in transit and the product total is unchanged at 50', abs($transit() - 12) < 0.001 && abs(total($T, $TP) - 50) < 0.001);
check('Main + Store + in transit == total', abs(qAt($TP, $main) + qAt($TP, $store) + $transit() - total($T, $TP)) < 0.001);
$sold = SaleModel::create(date('Y-m-d'), [['product_id'=>$TP, 'quantity'=>40, 'unit_price'=>9000]]);
check('stock in transit cannot be sold from Main (Main holds 38)', $sold['success'] === false, $sold['error'] ?? '');
$sold = SaleModel::create(date('Y-m-d'), [['product_id'=>$TP, 'quantity'=>1, 'unit_price'=>9000]], '', ['location_id'=>$store]);
check('nor sold at the Store before it arrives', $sold['success'] === false, $sold['error'] ?? '');
$ledgerTransit = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE tenant_id=? AND product_id=? AND location_id = 0', [$T, $TP]);
check('the in-transit ledger holds the 12', abs($ledgerTransit - 12) < 0.001);
check('total ledger still equals on-hand during transit', abs((float)Database::fetchValue('SELECT SUM(quantity) FROM stock_movements WHERE tenant_id=? AND product_id=?', [$T, $TP]) - total($T, $TP)) < 0.001);
check('Main ledger still equals Main quantity during transit', abs(ledgerAt($T, $TP, null) - qAt($TP, $main)) < 0.001);

[$rok] = TransferModel::receive((int)$tid);
check('receive ok', $rok === true);
check('the Store now has 12; nothing in transit; Main unchanged at 38', abs(qAt($TP, $store) - 12) < 0.001 && abs($transit()) < 0.001 && abs(qAt($TP, $main) - 38) < 0.001);
check('the in-transit ledger is back to zero', abs((float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE tenant_id=? AND product_id=? AND location_id = 0', [$T, $TP])) < 0.001);
[$again, $againMsg] = TransferModel::receive((int)$tid);
check('a transfer cannot be received twice', $again === false, $againMsg);
[$cn, $cnMsg] = TransferModel::cancel((int)$tid);
check('nor cancelled after it was received', $cn === false, $cnMsg);
check('ledgers match quantities after a received transfer', abs(ledgerAt($T, $TP, $store) - qAt($TP, $store)) < 0.001 && abs(ledgerAt($T, $TP, null) - qAt($TP, $main)) < 0.001);

echo "  -- cancel sends it back --\n";
[$d2, $tid2] = TransferModel::dispatch($TP, $store, $main, 5);      // from a non-main source this time
check('dispatch from the Store ok; Store 12 -> 7, 5 in transit', $d2 === true && abs(qAt($TP, $store) - 7) < 0.001 && abs($transit() - 5) < 0.001);
[$c2] = TransferModel::cancel((int)$tid2);
check('cancel returns the stock to the Store (7 -> 12)', $c2 === true && abs(qAt($TP, $store) - 12) < 0.001 && abs($transit()) < 0.001);
check('product total never moved (50, nothing sold)', abs(total($T, $TP) - 50) < 0.001);
[$d3] = TransferModel::dispatch($TP, $store, $main, 99);
check('dispatching more than the source holds is refused', $d3 === false);
check('Σ locations == total at the end', abs(qAt($TP, $main) + qAt($TP, $store) - total($T, $TP)) < 0.001);
check('the in-transit count is zero again', TransferModel::inTransitCount($T) === 0);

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
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$sp, 'quantity'=>1, 'unit_price'=>90]], '', ['location_id' => 999999]);
check('a location option is ignored for SMB (Tier-gated), sale still works', $r['success'] === true && SaleModel::find((int)$r['sale_id'])['location_id'] === null, $r['error'] ?? '');

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
