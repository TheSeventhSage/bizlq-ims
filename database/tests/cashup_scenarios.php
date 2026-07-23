<?php
/**
 * Phase 8 cash-up + operating-model scenario tests (FR-CASH, FR-RECON-10/11).
 *
 * Verifies: continuous mode lets sales happen with no open day while daily mode still gates them;
 * the period lock freezes backdated voids in continuous mode; expected cash = cash sales + cash
 * receipts − cash refunds (credit sales excluded); variance is counted − expected; within-threshold
 * self-finalizes, over-threshold requires an approve/reject decision that is audited; reject makes a
 * cash-up recountable; and an SMB (daily) tenant is byte-identical (INV-1).
 *
 *   php database/tests/cashup_scenarios.php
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
function makeTenant(string $suffix, string $tier, string $mode = 'daily'): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, operating_mode) VALUES (?,?,'pro','override',?,?)",
        ["__CASH_TEST__ {$suffix}", "cash{$suffix}@bizlq.local", $tier, $mode]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeProduct(int $t, string $name, float $qty, float $price = 100, float $cost = 50): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, "CashCat " . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$t, $c, $name, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['cash_up_approvals','cash_ups','return_lines','returns','credit_notes','customer_payments',
                  'invoices','customers','sale_batches','batches','sale_cost_lots','cost_lots','financial_ledger',
                  'sale_items','sales','stock_movements','closing_stock_records','opening_stock_records',
                  'business_days','inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

echo "\n=== A: operating mode gates sales (daily requires open day; continuous never does) ===\n";
$D = makeTenant('daily', 'enterprise', 'daily');
$_SESSION['tenant_id'] = $D;
check('daily mode resolved', ReconPolicy::mode($D) === 'daily');
check('daily + no open day → sales blocked', ReconPolicy::salesAllowed($D) === false);
BusinessDayModel::openDay();
check('daily + open day → sales allowed', ReconPolicy::salesAllowed($D) === true);

$C = makeTenant('cont', 'enterprise', 'continuous');
$_SESSION['tenant_id'] = $C;
check('continuous mode resolved', ReconPolicy::mode($C) === 'continuous');
check('continuous + no open day → sales allowed', ReconPolicy::salesAllowed($C) === true);
$cp = makeProduct($C, 'Widget', 100, 100, 40);
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$cp,'quantity'=>3,'unit_price'=>100]]);
check('sale records with NO open day (continuous)', $r['success'] === true, $r['error'] ?? '');
check('stock moved on that sale', abs((float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=?', [$cp]) - 97) < 0.001);

echo "\n=== B: continuous downgrades to daily if tier isn't enterprise (defence) ===\n";
Database::query("UPDATE tenants SET tier='smb' WHERE id=?", [$C]);
check('smb tenant cannot be continuous', ReconPolicy::mode($C) === 'daily');
Database::query("UPDATE tenants SET tier='enterprise' WHERE id=?", [$C]);

echo "\n=== C: period lock freezes backdated voids in continuous mode (FR-RECON-11) ===\n";
// Lock date = today → today's sale is within the lock → its void is blocked.
Database::query("UPDATE tenants SET period_lock_date=CURDATE() WHERE id=?", [$C]);
check('today is locked when lock=today', ReconPolicy::isLocked(date('Y-m-d'), $C) === true);
$v = SaleModel::void((int)$r['sale_id']);
check('void blocked inside locked period', $v['success'] === false, $v['error'] ?? '');
// Move the lock back to yesterday → today's void is allowed again.
Database::query("UPDATE tenants SET period_lock_date=DATE_SUB(CURDATE(), INTERVAL 1 DAY) WHERE id=?", [$C]);
check('today not locked when lock=yesterday', ReconPolicy::isLocked(date('Y-m-d'), $C) === false);
$v2 = SaleModel::void((int)$r['sale_id']);
check('void allowed outside locked period', $v2['success'] === true, $v2['error'] ?? '');
Database::query("UPDATE tenants SET period_lock_date=NULL WHERE id=?", [$C]);

echo "\n=== D: expected cash = cash sales + cash receipts − cash refunds (credit excluded) ===\n";
$E = makeTenant('exp', 'enterprise', 'continuous');
$_SESSION['tenant_id'] = $E;
$ep = makeProduct($E, 'Gizmo', 1000, 100, 40);
[$cok, $cust] = CustomerModel::create(['name' => 'Buyer']);
// Cash sale: 5 × 100 = 500 gross (no tax configured).
SaleModel::create(date('Y-m-d'), [['product_id'=>$ep,'quantity'=>5,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>false]);
// Credit sale: 4 × 100 = 400 → an unpaid invoice, must be EXCLUDED from expected cash.
$cr = SaleModel::create(date('Y-m-d'), [['product_id'=>$ep,'quantity'=>4,'unit_price'=>100]], '', ['customer_id'=>$cust,'credit'=>true]);
// Cash receipt against that invoice: 150.
InvoiceModel::recordPayment((int)$cr['invoice_id'], 150, 'cash');
// Cash refund: return 1 unit of the cash sale → 100 back out of the drawer.
$cashSale = (int)Database::fetchValue("SELECT id FROM sales WHERE tenant_id=? AND payment_type='cash' ORDER BY id LIMIT 1", [$E]);
$csi = (int)Database::fetchValue('SELECT id FROM sale_items WHERE sale_id=? LIMIT 1', [$cashSale]);
ReturnModel::create($cashSale, [['sale_item_id'=>$csi, 'quantity'=>1]], 'cash', 'test refund');
$exp = CashUpModel::expectedCash(date('Y-m-d'), $E);
check('cash sales = 500', abs($exp['sales'] - 500) < 0.01, 'sales=' . $exp['sales']);
check('cash receipts = 150', abs($exp['receipts'] - 150) < 0.01, 'receipts=' . $exp['receipts']);
check('cash refunds = 100', abs($exp['refunds'] - 100) < 0.01, 'refunds=' . $exp['refunds']);
check('expected = 500 + 150 − 100 = 550', abs($exp['expected'] - 550) < 0.01, 'expected=' . $exp['expected']);

echo "\n=== E: variance within threshold self-finalizes ===\n";
Database::query("UPDATE tenants SET cash_variance_threshold=50 WHERE id=?", [$E]);
[$ook, $cu] = CashUpModel::open(date('Y-m-d'));
check('cash-up opened with expected 550', abs((float)$cu['expected_cash'] - 550) < 0.01, 'exp=' . $cu['expected_cash']);
CashUpModel::recordCount((int)$cu['id'], 540); // variance −10, within ±50
$cu = CashUpModel::find((int)$cu['id']);
check('variance = −10', abs((float)$cu['variance'] + 10) < 0.01, 'var=' . $cu['variance']);
check('within threshold → no approval required', CashUpModel::requiresApproval($cu, $E) === false);
[$dok] = CashUpModel::decide((int)$cu['id'], 'approved', 'looks fine');
check('self-finalize approved', $dok);
check('status = approved', CashUpModel::find((int)$cu['id'])['status'] === 'approved');
check('decision audited', count(CashUpModel::approvals((int)$cu['id'], $E)) === 1);

echo "\n=== F: over-threshold requires approval; reject → recountable ===\n";
[$o2, $cu2] = CashUpModel::open(date('Y-m-d'), 'evening');
CashUpModel::recordCount((int)$cu2['id'], 400); // variance −150, over ±50
$cu2 = CashUpModel::find((int)$cu2['id']);
check('over threshold → approval required', CashUpModel::requiresApproval($cu2, $E) === true, 'var=' . $cu2['variance']);
CashUpModel::decide((int)$cu2['id'], 'rejected', 'recount please');
$cu2 = CashUpModel::find((int)$cu2['id']);
check('reject → status back to counted', $cu2['status'] === 'counted', 'status=' . $cu2['status']);
check('rejection audited', count(CashUpModel::approvals((int)$cu2['id'], $E)) === 1);
CashUpModel::recordCount((int)$cu2['id'], 545); // recount, now within threshold
CashUpModel::decide((int)$cu2['id'], 'approved', 'ok now');
check('recount + approve finalizes', CashUpModel::find((int)$cu2['id'])['status'] === 'approved');
check('scope is idempotent (2 shifts, not duplicated)',
    (int)Database::fetchValue('SELECT COUNT(*) FROM cash_ups WHERE tenant_id=? AND business_date=CURDATE()', [$E]) === 2);

echo "\n=== G: SMB (daily) tenant unaffected - INV-1 ===\n";
$S = makeTenant('smb', 'smb', 'daily');
$_SESSION['tenant_id'] = $S;
$sp = makeProduct($S, 'Thing', 20, 90, 40);
check('SMB is daily mode', ReconPolicy::mode($S) === 'daily');
check('SMB + no day → sales blocked (unchanged)', ReconPolicy::salesAllowed($S) === false);
BusinessDayModel::openDay();
$rs = SaleModel::create(date('Y-m-d'), [['product_id'=>$sp,'quantity'=>5,'unit_price'=>90]]);
check('SMB sale works with open day', $rs['success'] === true, $rs['error'] ?? '');
// Daily void guard still keyed to the (open) day being closed, not a period lock.
check('SMB today not locked while day open', ReconPolicy::isLocked(date('Y-m-d'), $S) === false);
$sv = SaleModel::void((int)$rs['sale_id']);
check('SMB same-day void works', $sv['success'] === true, $sv['error'] ?? '');

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
