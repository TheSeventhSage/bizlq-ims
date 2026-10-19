<?php
// Plan SAL, CSH, FIN, CUS, RET, UOM, DAY, STK: figures and business rules on an Enterprise business.
require __DIR__ . '/_plan.php';

$T = planTenant('money', 'enterprise');
$u = planUser($T, 'pm_owner');
asTenant($T, $u);
Database::query("UPDATE tenants SET operating_mode = 'daily' WHERE id = ?", [$T]);
BusinessDayModel::openDay();
$today = date('Y-m-d');
$sale = fn(array $items, array $opts = []) => SaleModel::create($today, $items, '', $opts);
$row  = fn(int $id) => Database::fetchOne('SELECT * FROM sales WHERE id = ?', [$id]);

echo "\n=== SAL: sale figures ===\n";
$a = planProduct($T, 'A', 33333, 10000, 100); $b = planProduct($T, 'B', 33333, 10000, 100); $c = planProduct($T, 'C', 33334, 10000, 100);
$s = $sale([['product_id' => $a, 'quantity' => 1, 'unit_price' => 33333], ['product_id' => $b, 'quantity' => 2, 'unit_price' => 33333], ['product_id' => $c, 'quantity' => 3, 'unit_price' => 33334]]);
$r = $row($s['sale_id']);
tcase('SAL-01', 'gross is the exact sum of qty x price with no tax', (int)$r['gross_total'] === 33333 + 66666 + 100002 && (int)$r['revenue'] === (int)$r['gross_total'], 'gross ' . $r['gross_total']);
$s = $sale([['product_id' => $a, 'quantity' => 1, 'unit_price' => 33333], ['product_id' => $b, 'quantity' => 1, 'unit_price' => 33333], ['product_id' => $c, 'quantity' => 1, 'unit_price' => 33334]], ['order_discount' => 10000]);
$lines = Database::fetchAll('SELECT discount_amount, line_revenue FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
tcase('SAL-02', 'an order discount of N100 is allocated exactly, no line negative', array_sum(array_column($lines, 'discount_amount')) == 10000 && min(array_column($lines, 'line_revenue')) >= 0 && (int)$row($s['sale_id'])['revenue'] === 100000 - 10000, 'discounts ' . implode('/', array_column($lines, 'discount_amount')));

[$okTc, $vat] = TaxModel::create(['name' => 'VAT 7.5%', 'rate' => 7.5]);
$v = planProduct($T, 'Vatable', 100000, 50000, 100);
TaxModel::setProductClass($v, (int)$vat);
$s = $sale([['product_id' => $v, 'quantity' => 1, 'unit_price' => 100000]]); $r = $row($s['sale_id']);
tcase('SAL-03', 'VAT 7.5% on N1,000.00 is N75.00, gross N1,075.00', (int)$r['tax_total'] === 7500 && (int)$r['gross_total'] === 107500, 'tax ' . $r['tax_total'] . ' gross ' . $r['gross_total']);
$tiny = planProduct($T, 'Tiny', 13, 5, 100); TaxModel::setProductClass($tiny, (int)$vat);
$s = $sale([['product_id' => $tiny, 'quantity' => 1, 'unit_price' => 13]]);
tcase('SAL-04', 'VAT on 13 kobo rounds half-up to 1 kobo; total tax equals the sum of line taxes', (int)$row($s['sale_id'])['tax_total'] === 1, 'tax ' . $row($s['sale_id'])['tax_total'] . ' kobo');
$cols = array_column(Database::fetchAll('SHOW COLUMNS FROM tenants'), 'Field');
$incl = count(array_filter($cols, fn($f) => str_contains($f, 'inclusive') || str_contains($f, 'tax_mode') || str_contains($f, 'price_includes')));
tcase('SAL-05', 'a VAT-inclusive price option exists (shelf N1,075 = till N1,075)', $incl > 0, $incl ? '' : 'no setting for VAT-inclusive prices; VAT is always added on top', 'RV-07');

$s = $sale([['product_id' => $a, 'quantity' => 1, 'unit_price' => 1]]);
tcase('SAL-06a', 'selling far below cost (N0.01 against cost N100) needs approval or a warning', !$s['success'] || Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action LIKE '%override%'", [$T]) > 0, $s['success'] ? 'sale #' . $s['sale_id'] . ' recorded silently at 1 kobo' : '', 'RV-12');
$s = $sale([['product_id' => $a, 'quantity' => 1, 'unit_price' => 33333, 'discount' => 33333]]);
tcase('SAL-06b', 'a 100% line discount needs a permission or approval', !$s['success'], $s['success'] ? 'recorded with revenue ' . $row($s['sale_id'])['revenue'] : '', 'RV-12');
$pm = Database::fetchValue('SELECT payment_method FROM sales WHERE id = ?', [$s['sale_id']]);
tcase('SAL-07', 'a sale records how it was paid (cash, POS, transfer)', $pm !== null, 'payment_method is ' . var_export($pm, true) . '; the sale form has no payment method', 'RV-04');
$x = planProduct($T, 'Two-line', 1000, 500, 5);
$s = $sale([['product_id' => $x, 'quantity' => 3, 'unit_price' => 1000], ['product_id' => $x, 'quantity' => 3, 'unit_price' => 1000]]);
tcase('SAL-08', 'two lines of one product that exceed stock together are refused cleanly', !$s['success'] && abs(onHand($x) - 5) < 0.001, $s['success'] ? 'sale went through' : 'refused: ' . $s['error']);

echo "\n=== CSH: cash-up expected cash ===\n";
$T2 = planTenant('cashup', 'enterprise'); $u2 = planUser($T2, 'pm_cash'); asTenant($T2, $u2);
Database::query("UPDATE tenants SET operating_mode = 'daily' WHERE id = ?", [$T2]); BusinessDayModel::openDay();
Database::query("INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, 'cash.opening_float', '1000000', NOW())", [$T2]);
$g = planProduct($T2, 'Goods', 1000000, 500000, 100);
$cashSale = SaleModel::create($today, [['product_id' => $g, 'quantity' => 5, 'unit_price' => 1000000]]);      // N50,000 paid in cash
SaleModel::create($today, [['product_id' => $g, 'quantity' => 3, 'unit_price' => 1000000]], '', ['payments' => [['method' => 'pos', 'amount' => 3000000]]]);       // thirty thousand naira paid by the POS terminal
SaleModel::create($today, [['product_id' => $g, 'quantity' => 2, 'unit_price' => 1000000]], '', ['payments' => [['method' => 'transfer', 'amount' => 2000000]]]);  // twenty thousand naira paid by bank transfer today
$item = Database::fetchOne('SELECT id FROM sale_items WHERE sale_id = ?', [$cashSale['sale_id']]);
ReturnModel::create((int)$cashSale['sale_id'], [['sale_item_id' => $item['id'], 'quantity' => 0.2]], 'cash', 'refund', $T2); // N2,000 cash refund
ExpenseModel::create('Fuel', 500000, $today, 'paid from the drawer');                                         // N5,000 from the drawer
$exp = CashUpModel::expectedCash($today, $T2);
tcase('CSH-01', 'expected cash = float N10,000 + cash N50,000 - refund N2,000 - drawer expense N5,000 = N53,000', $exp['expected'] === 5300000, 'system expects N' . number_format($exp['expected'] / 100, 2), 'RV-04, RV-05');

echo "\n=== FIN: profit after a return ===\n";
$pnl = FinancialModel::pnl($today, $today, $T2);
$ledgerRev = (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'revenue'", [$T2]);
tcase('FIN-02', 'P&L revenue is reduced by the N2,000 return (N98,000)', $pnl['revenue'] === 9800000, 'P&L revenue N' . number_format($pnl['revenue'] / 100, 2), 'RV-06');
tcase('FIN-03', 'P&L revenue equals the financial ledger', $pnl['revenue'] === $ledgerRev, 'P&L ' . $pnl['revenue'] . ' vs ledger ' . $ledgerRev, 'RV-06');
$vatR = TaxModel::vatReport($today, $today, $T2);
$vatNet = (int)$vatR['sales_net'] - (int)$vatR['returns_net'];
tcase('FIN-03b', 'P&L and VAT report agree on net sales', $vatNet === $pnl['revenue'], 'VAT report net ' . $vatNet . ' vs P&L ' . $pnl['revenue'], 'RV-06');
tcase('FIN-01', 'dashboard revenue today equals completed sales minus returns, by independent SQL', SaleModel::todayRevenue($T2) === (int)Database::fetchValue("SELECT (SELECT COALESCE(SUM(revenue),0) FROM sales WHERE tenant_id=? AND sale_date=? AND status='completed') - (SELECT COALESCE(SUM(refund_net),0) FROM `returns` WHERE tenant_id=? AND return_date=?)", [$T2, $today, $T2, $today]));

echo "\n=== CUS: credit limit ===\n";
asTenant($T, $u);
[$okC, $cust] = CustomerModel::create(['name' => 'Credit Buyer', 'credit_limit' => 100000]);
$s = $sale([['product_id' => $a, 'quantity' => 1, 'unit_price' => 500000]], ['customer_id' => $cust, 'credit' => true]);
tcase('CUS-01', 'a credit sale of N5,000 over a N1,000 credit limit is refused or needs approval', !$s['success'], $s['success'] ? 'credit sale recorded, invoice #' . $s['invoice_id'] : '', 'RV-13');

echo "\n=== RET: returns ===\n";
$rr = planProduct($T, 'Return rounding', 20, 10, 100); TaxModel::setProductClass($rr, (int)$vat);
$s = $sale([['product_id' => $rr, 'quantity' => 3, 'unit_price' => 20]]);
$si = Database::fetchOne('SELECT id, tax_amount, line_revenue FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
for ($i = 0; $i < 3; $i++) ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 1]], 'cash', 'one at a time', $T);
$back = Database::fetchOne('SELECT SUM(refund_net) n, SUM(refund_tax) t FROM `returns` WHERE sale_id = ?', [$s['sale_id']]);
tcase('RET-01', 'three returns of one item refund exactly the line (60 kobo) and its tax (' . $si['tax_amount'] . ' kobo)', (int)$back['n'] === (int)$si['line_revenue'] && (int)$back['t'] === (int)$si['tax_amount'], 'refunded net ' . $back['n'] . ', tax ' . $back['t'], 'RV-16');
$dmg = planProduct($T, 'Damaged return', 1000, 500, 10);
$s = $sale([['product_id' => $dmg, 'quantity' => 1, 'unit_price' => 1000]]);
$si = Database::fetchOne('SELECT id FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
$beforeWo = onHand($dmg);
$wo = ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 1, 'write_off' => true]], 'cash', 'arrived broken', $T);
$woLine = Database::fetchOne('SELECT disposition, line_cogs FROM return_lines WHERE sale_item_id = ?', [$si['id']]);
tcase('RET-02', 'a damaged return can be written off instead of going back on the shelf', ($wo['success'] ?? false) && abs(onHand($dmg) - $beforeWo) < 0.0001 && ($woLine['disposition'] ?? '') === 'write_off',
      'return ' . (($wo['success'] ?? false) ? 'ok' : 'refused') . '; on hand ' . $beforeWo . ' -> ' . onHand($dmg) . '; disposition ' . ($woLine['disposition'] ?? 'none'), 'RV-14');

echo "\n=== UOM: weighed goods ===\n";
$kg = planProduct($T, 'Rice (kg)', 150000, 100000, 10, 'kg');
// Weighed goods sell in fractions of the base unit (F-060).
$s = $sale([['product_id' => $kg, 'quantity' => 0.001, 'unit_price' => 150000]]);
tcase('UOM-02a', 'selling 1 g of rice kept in kg leaves 9.999 kg', $s['success'] && abs(onHand($kg) - 9.999) < 0.0001, ($s['success'] ? 'on hand ' . onHand($kg) . ' kg' : 'refused: ' . ($s['error'] ?? '')), 'RV-03');
$s = $sale([['product_id' => $kg, 'quantity' => 0.25, 'unit_price' => 150000]]);
tcase('UOM-02b', 'selling 250 g more leaves 9.749 kg', abs(onHand($kg) - 9.749) < 0.0001, 'on hand ' . onHand($kg) . ' kg', 'RV-03');

echo "\n=== STK: ledger after everything above ===\n";
$drift = Database::fetchAll('SELECT i.product_id, i.quantity, (SELECT COALESCE(SUM(quantity),0) FROM stock_movements m WHERE m.product_id = i.product_id) s FROM inventory i WHERE i.tenant_id IN (?,?)', [$T, $T2]);
$bad = array_filter($drift, fn($r) => abs($r['quantity'] - $r['s']) > 0.001);
tcase('STK-01a', 'on hand equals the sum of movements for every product', !$bad, $bad ? count($bad) . ' product(s) differ' : count($drift) . ' products checked');
$chainBad = 0;
foreach (array_column($drift, 'product_id') as $pid) {
    $run = 0.0;
    foreach (Database::fetchAll('SELECT quantity, balance_after FROM stock_movements WHERE product_id = ? ORDER BY id', [$pid]) as $m) {
        $run += (float)$m['quantity'];
        if ($m['balance_after'] === null || abs($run - (float)$m['balance_after']) > 0.001) { $chainBad++; break; }
    }
}
tcase('STK-01b', 'balance after is a continuous running total for every product', $chainBad === 0, $chainBad . ' product(s) with a break');

echo "\n=== DAY: business day rules ===\n";
$T3 = planTenant('day', 'smb'); $u3 = planUser($T3, 'pm_day'); asTenant($T3, $u3);
Database::query("INSERT INTO business_days (tenant_id, `date`, `status`, opened_at) VALUES (?, ?, 'open', ?)", [$T3, date('Y-m-d', strtotime('-1 day')), date('Y-m-d 18:00:00', strtotime('-1 day'))]);
tcase('DAY-05', 'a day opened at 18:00 yesterday still allows sales after midnight', ReconPolicy::salesAllowed($T3), 'sales allowed: ' . var_export(ReconPolicy::salesAllowed($T3), true), 'RV-11');
// A business with one day: open, close, then try to open it again.
$T6 = planTenant('day6', 'smb'); $u6 = planUser($T6, 'pm_day6'); asTenant($T6, $u6);
BusinessDayModel::openDay(); BusinessDayModel::closeDay();
$closed = BusinessDayModel::isClosedOn(date('Y-m-d'), $T6);
try { BusinessDayModel::openDay(); } catch (RuntimeException) {}
$reopened = BusinessDayModel::isOpenOn(date('Y-m-d'), $T6);
$audited = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action LIKE 'day.%'", [$T6]);
tcase('DAY-06', 'reopening a closed day is controlled and recorded', $closed && (!$reopened || $audited > 0), 'closed=' . var_export($closed, true) . ', reopened=' . var_export($reopened, true) . ', day audit entries=' . $audited, 'RV-25');
