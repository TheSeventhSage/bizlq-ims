<?php
/**
 * Phase 6 returns / tax / discounts scenario tests (FR-RET, FR-TAX).
 *
 * Verifies: tax class inheritance (category → product override), net-vs-gross money model,
 * line + order discounts landing BEFORE tax, a credit invoice raised for GROSS, returns
 * restocking + reversing the ledger on the CURRENT day (even for a sale from a closed day),
 * over-return blocked, credit notes offsetting a customer balance, the VAT report, and an SMB
 * tenant computing exactly as before (FR-TAX-06 / INV-1).
 *
 *   php database/tests/returns_tax_scenarios.php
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
        ["__RET_TEST__ {$suffix}", "ret{$suffix}@bizlq.local", $tier]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeCategory(int $t, string $name): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, $name . ' ' . uniqid()]);
    return (int)Database::lastInsertId();
}
/** Money is integer kobo. These tests are written in naira for readability: N() takes naira in, K() gives naira out. */
function N(float $naira): int { return Money::parse($naira); }
function K(mixed $kobo): float { return ((int)$kobo) / 100; }
function makeProduct(int $t, int $cat, string $name, float $qty, float $price = 100, float $cost = 50): int {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$t, $cat, $name, N($cost), N($price)]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}
function qtyOf(int $t, int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=?', [$p, $t]); }
function ledgerSum(int $t, string $type): float {
    return K(Database::fetchValue('SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id=? AND type=?', [$t, $type]));
}

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['return_lines','returns','credit_notes','customer_payments','invoices','customers',
                  'sale_cost_lots','cost_lots','grn_lines','goods_receipts','po_lines','purchase_orders','suppliers',
                  'financial_ledger','sale_items','sales','stock_movements','closing_stock_records',
                  'opening_stock_records','business_days','inventory','products','categories','tax_classes','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

// ── Enterprise tenant with tax classes ────────────────────────────────────────
$T = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $T;
[$vok, $vat]  = TaxModel::create(['name' => 'Standard VAT', 'rate' => 7.5, 'is_default' => 1]);
[$zok, $zero] = TaxModel::create(['name' => 'Zero-rated', 'rate' => 0]);
$cat = makeCategory($T, 'Taxed');
TaxModel::setCategoryClass($cat, $vat);
$pid  = makeProduct($T, $cat, 'Widget', 1000, 100, 50);   // inherits VAT 7.5%
$pidZ = makeProduct($T, $cat, 'Book', 1000, 200, 80);     // will override to zero-rated
TaxModel::setProductClass($pidZ, $zero);
BusinessDayModel::openDay();

echo "\n=== A: tax class resolution - product override beats category inheritance ===\n";
check('inherited rate is 7.5', abs(TaxModel::rateForProduct($pid) - 7.5) < 0.001, 'rate=' . TaxModel::rateForProduct($pid));
check('overridden rate is 0', abs(TaxModel::rateForProduct($pidZ) - 0) < 0.001, 'rate=' . TaxModel::rateForProduct($pidZ));

echo "\n=== B: net/tax/gross money model (revenue is NET of tax) ===\n";
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>10,'unit_price'=>N(100)]]);
check('sale ok', $r['success'] === true, $r['error'] ?? '');
$s = SaleModel::find($r['sale_id']);
check('revenue (net) = 1000', abs(K($s['revenue']) - 1000) < 0.01, 'rev=' . $s['revenue']);
check('tax_total = 75 (7.5%)', abs(K($s['tax_total']) - 75) < 0.01, 'tax=' . $s['tax_total']);
check('gross_total = 1075', abs(K($s['gross_total']) - 1075) < 0.01, 'gross=' . $s['gross_total']);
check('gross_profit uses NET revenue (1000-500=500)', abs(K($s['gross_profit']) - 500) < 0.01, 'gp=' . $s['gross_profit']);

echo "\n=== C: zero-rated product charges no tax ===\n";
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pidZ,'quantity'=>2,'unit_price'=>N(200)]]);
$s = SaleModel::find($r['sale_id']);
check('zero-rated tax = 0', abs(K($s['tax_total'])) < 0.01, 'tax=' . $s['tax_total']);
check('zero-rated gross == revenue', abs(K($s['gross_total']) - K($s['revenue'])) < 0.01);

echo "\n=== D: line discount applies BEFORE tax ===\n";
// 10 × 100 = 1000, less 100 discount = 900 net; tax 7.5% of 900 = 67.50; gross 967.50
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>10,'unit_price'=>N(100),'discount'=>N(100)]]);
$s = SaleModel::find($r['sale_id']);
check('discount_total = 100', abs(K($s['discount_total']) - 100) < 0.01, 'disc=' . $s['discount_total']);
check('net revenue = 900', abs(K($s['revenue']) - 900) < 0.01, 'rev=' . $s['revenue']);
check('tax on discounted net = 67.50', abs(K($s['tax_total']) - 67.50) < 0.01, 'tax=' . $s['tax_total']);
check('gross = 967.50', abs(K($s['gross_total']) - 967.50) < 0.01, 'gross=' . $s['gross_total']);

echo "\n=== E: order-level discount allocates pro-rata across lines, before tax ===\n";
// Lines: 10×100 = 1000 (VAT) and 1×200 = 200 (zero). Order discount 120 → pro-rata 100 / 20.
// Net = 900 + 180 = 1080. Tax = 7.5% of 900 = 67.50 (+0 on zero-rated). Gross = 1147.50
$r = SaleModel::create(date('Y-m-d'), [
    ['product_id'=>$pid,  'quantity'=>10, 'unit_price'=>N(100)],
    ['product_id'=>$pidZ, 'quantity'=>1,  'unit_price'=>N(200)],
], '', ['order_discount' => N(120)]);
$s = SaleModel::find($r['sale_id']);
check('order discount_total = 120', abs(K($s['discount_total']) - 120) < 0.01, 'disc=' . $s['discount_total']);
check('net revenue = 1080', abs(K($s['revenue']) - 1080) < 0.01, 'rev=' . $s['revenue']);
check('tax only on the taxed line = 67.50', abs(K($s['tax_total']) - 67.50) < 0.01, 'tax=' . $s['tax_total']);
check('gross = 1147.50', abs(K($s['gross_total']) - 1147.50) < 0.01, 'gross=' . $s['gross_total']);

echo "\n=== F: a credit sale invoices the GROSS (revenue + tax) ===\n";
[$cok, $cust] = CustomerModel::create(['name' => 'Beta Ltd', 'email' => 'beta@x.test']);
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>10,'unit_price'=>N(100)]], '', ['customer_id'=>$cust,'credit'=>true]);
$inv = InvoiceModel::find((int)$r['invoice_id']);
check('invoice total = gross 1075', abs(K($inv['total']) - 1075) < 0.01, 'total=' . $inv['total']);
check('customer balance = 1075', abs(K(CustomerModel::balance($cust)) - 1075) < 0.01, 'bal=' . K(CustomerModel::balance($cust)));
$creditSaleId = (int)$r['sale_id'];

echo "\n=== G: a return restocks, reverses the ledger, and is capped at what was sold ===\n";
$before   = qtyOf($T, $pid);
$revBefore = ledgerSum($T, 'revenue');
$cogsBefore = ledgerSum($T, 'cogs');
$items = SaleModel::items($creditSaleId);
$si = $items[0];
// Return 4 of the 10 sold: net 400, tax 30, gross 430, cogs 200.
$ret = ReturnModel::create($creditSaleId, [['sale_item_id'=>$si['id'], 'quantity'=>4]], 'credit_note', 'Damaged');
check('return ok', $ret['success'] === true, $ret['error'] ?? '');
$R = ReturnModel::find((int)$ret['return_id']);
check('refund_net = 400', abs(K($R['refund_net']) - 400) < 0.01, 'net=' . $R['refund_net']);
check('refund_tax = 30', abs(K($R['refund_tax']) - 30) < 0.01, 'tax=' . $R['refund_tax']);
check('refund_gross = 430', abs(K($R['refund_gross']) - 430) < 0.01, 'gross=' . $R['refund_gross']);
check('stock restocked by 4', abs(qtyOf($T, $pid) - ($before + 4)) < 0.01, 'qty=' . qtyOf($T, $pid));
check('ledger revenue reversed by 400', abs(ledgerSum($T,'revenue') - ($revBefore - 400)) < 0.01);
check('ledger cogs reversed by 200', abs(ledgerSum($T,'cogs') - ($cogsBefore - 200)) < 0.01);
check('return movement typed `return`',
    (int)Database::fetchValue("SELECT COUNT(*) FROM stock_movements WHERE tenant_id=? AND movement_type='return' AND reference_id=?", [$T, $ret['return_id']]) === 1);
check('ledger contra rows dated TODAY',
    (int)Database::fetchValue("SELECT COUNT(*) FROM financial_ledger WHERE tenant_id=? AND reference_type='return' AND reference_id=? AND ledger_date=?", [$T, $ret['return_id'], date('Y-m-d')]) === 2);

echo "\n=== I: the credit note offset the customer's balance ===\n";
// Invoice was 1075; a 430 credit note settles part of it → balance 645.
check('balance reduced by the credit note', abs(K(CustomerModel::balance($cust)) - 645) < 0.01, 'bal=' . K(CustomerModel::balance($cust)));
check('credit note recorded + fully applied',
    abs(K(Database::fetchValue('SELECT COALESCE(SUM(applied_amount),0) FROM credit_notes WHERE tenant_id=? AND customer_id=?', [$T, $cust])) - 430) < 0.01);
check('settled through the AR subledger',
    (int)Database::fetchValue("SELECT COUNT(*) FROM customer_payments WHERE tenant_id=? AND method='credit_note'", [$T]) >= 1);
check('no revenue double-count: credit note posted nothing to the ledger',
    (int)Database::fetchValue("SELECT COUNT(*) FROM financial_ledger WHERE tenant_id=? AND reference_type='credit_note'", [$T]) === 0);

echo "\n=== H: over-return is blocked (only 6 of that line remain) ===\n";
$bad = ReturnModel::create($creditSaleId, [['sale_item_id'=>$si['id'], 'quantity'=>7]], 'cash');
check('over-return blocked', $bad['success'] === false, $bad['error'] ?? '');
$ok2 = ReturnModel::create($creditSaleId, [['sale_item_id'=>$si['id'], 'quantity'=>6]], 'credit_note');
check('returning the exact remainder is allowed', $ok2['success'] === true, $ok2['error'] ?? '');

echo "\n=== J: a return works against a sale from an ALREADY-CLOSED day (FR-RET-04) ===\n";
// Simulate: backdate the credit sale to yesterday and close that day. The return must still work,
// posting to TODAY without touching yesterday's numbers.
$yday = date('Y-m-d', strtotime('-1 day'));
$r = SaleModel::create(date('Y-m-d'), [['product_id'=>$pid,'quantity'=>5,'unit_price'=>N(100)]]);
$oldSale = (int)$r['sale_id'];
Database::query('UPDATE sales SET sale_date=? WHERE id=?', [$yday, $oldSale]);
Database::query("INSERT INTO business_days (tenant_id, `date`, status) VALUES (?,?,'closed')", [$T, $yday]);
$oldItems = SaleModel::items($oldSale);
$ret2 = ReturnModel::create($oldSale, [['sale_item_id'=>$oldItems[0]['id'], 'quantity'=>2]], 'cash', 'Late return');
check('return against a closed-day sale succeeds', $ret2['success'] === true, $ret2['error'] ?? '');
$R2 = ReturnModel::find((int)$ret2['return_id']);
check('it is dated TODAY, not the sale date', $R2['return_date'] === date('Y-m-d'), 'date=' . $R2['return_date']);
check("yesterday's ledger untouched",
    (int)Database::fetchValue("SELECT COUNT(*) FROM financial_ledger WHERE tenant_id=? AND reference_type='return' AND ledger_date=?", [$T, $yday]) === 0);

echo "\n=== K: VAT report (FR-TAX-05) ===\n";
$rep = TaxModel::vatReport(date('Y-m-d'), date('Y-m-d'));
$expectedOutput = (float)Database::fetchValue(
    "SELECT COALESCE(SUM(si.tax_amount),0) FROM sale_items si JOIN sales s ON s.id=si.sale_id
      WHERE s.tenant_id=? AND s.status='completed' AND s.sale_date=?", [$T, date('Y-m-d')]);
$expectedReturns = (float)Database::fetchValue(
    "SELECT COALESCE(SUM(rl.tax_amount),0) FROM return_lines rl JOIN `returns` r ON r.id=rl.return_id
      WHERE r.tenant_id=? AND r.return_date=?", [$T, date('Y-m-d')]);
check('output tax matches sale_items', $rep['output_tax'] === (int)$expectedOutput, 'out=' . $rep['output_tax']);
check('returns tax is credited back', $rep['returns_tax'] === (int)$expectedReturns, 'ret=' . $rep['returns_tax']);
check('net output = output − returns', $rep['net_output_tax'] === $rep['output_tax'] - $rep['returns_tax']);
check('net payable = net output − input', $rep['net_payable'] === $rep['net_output_tax'] - $rep['input_tax']);

echo "\n=== L: SMB tenant unaffected - no tax, no discount, gross == revenue (FR-TAX-06) ===\n";
$S = makeTenant('smb', 'smb');
$_SESSION['tenant_id'] = $S;
$scat = makeCategory($S, 'Plain');
$sp = makeProduct($S, $scat, 'Gizmo', 100, 90, 40);
BusinessDayModel::openDay();
$rs = SaleModel::create(date('Y-m-d'), [['product_id'=>$sp,'quantity'=>5,'unit_price'=>N(90)]]);
check('SMB sale ok', $rs['success'] === true, $rs['error'] ?? '');
$ss = SaleModel::find($rs['sale_id']);
check('SMB revenue = 450 (qty × price)', abs(K($ss['revenue']) - 450) < 0.01, 'rev=' . $ss['revenue']);
check('SMB tax = 0', abs(K($ss['tax_total'])) < 0.01);
check('SMB discount = 0', abs(K($ss['discount_total'])) < 0.01);
check('SMB gross == revenue', abs(K($ss['gross_total']) - K($ss['revenue'])) < 0.01);
check('SMB gross_profit = 450-200 = 250', abs(K($ss['gross_profit']) - 250) < 0.01, 'gp=' . $ss['gross_profit']);
// Even if an SMB tenant somehow had a tax class row, the tier gate keeps the rate at 0.
check('SMB rateForProduct is 0 (tier-gated)', abs(TaxModel::rateForProduct($sp) - 0) < 0.001);
check('SMB wrote no returns', (int)Database::fetchValue('SELECT COUNT(*) FROM `returns` WHERE tenant_id=?', [$S]) === 0);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
