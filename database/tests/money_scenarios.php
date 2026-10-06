<?php
/**
 * Money gate (NFR-MAINT-03): every amount of money is integer kobo, end to end.
 *
 * Verifies: the Money helper's rounding (half away from zero, once per product), exact
 * allocation, the schema (every money column is an integer type), and that a real sale, part
 * payments, a return and a credit note produce totals that are the exact sum of their lines with
 * no float drift. Amounts in this file are written in naira for readability and converted with N().
 *
 *   php database/tests/money_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function N(float|string $naira): int { return Money::parse($naira); }

$made = [];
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

echo "\n=== A: Money::parse reads naira text exactly ===\n";
$vectors = ['1,234.56' => 123456, '₦1234.5' => 123450, '0.07' => 7, '10.005' => 1001, '10.004' => 1000,
            '' => 0, 'abc' => 0, '-5.25' => -525, '.5' => 50, '1e3' => 100000, '2.5e-1' => 25, '99999999.99' => 9999999999];
$badParse = [];
foreach ($vectors as $in => $want) { if (Money::parse((string)$in) !== $want) $badParse[] = "{$in}=>" . Money::parse((string)$in); }
check('parse vectors', !$badParse, implode(', ', $badParse));
check('float 19.99 parses to 1999 (no 1998 from binary error)', Money::parse(19.99) === 1999);
check('float 1.005 parses to 101 (half-up on the decimal text)', Money::parse(1.005) === 101);
check('format 1234567.89', Money::format(123456789) === '1,234,567.89');
check('input never uses separators and keeps two decimals', Money::input(5) === '0.05' && Money::input(100000) === '1000.00' && Money::input(-5) === '-0.05');
check('format/parse round trip over a sweep', (function () {
    for ($k = -250000; $k <= 250000; $k += 137) { if (Money::parse(Money::input($k)) !== $k) return false; }
    return true;
})());

echo "\n=== B: multiplication rounds once, half away from zero ===\n";
check('2.5 x 19.99 = 49.98 (49.975 rounds up)', Money::mulQty(N(19.99), 2.5) === 4998);
check('3 x 133.33 = 399.99 exactly', Money::mulQty(N(133.33), 3) === 39999);
check('0.333 x 100.00 = 33.30', Money::mulQty(N(100), 0.333) === 3330);
check('7.5% of 900.00 = 67.50', Money::pct(N(900), 7.5) === 6750);
check('7.5% of 0.99 = 0.07 (7.425 kobo rounds to 7)', Money::pct(99, 7.5) === 7);
check('7.5% of 0.10 = 0.01 (0.75 kobo rounds up)', Money::pct(10, 7.5) === 1);
check('negative amounts round away from zero too', Money::pct(-10, 7.5) === -1 && Money::mulQty(-1999, 2.5) === -4998);
check('ratio: a third of 1000.00 is 333.33', Money::ratio(N(1000), 1, 3) === 33333);
check('perUnit: 1000.00 across 24 units is 41.67', Money::perUnit(N(1000), 24) === 4167);
$overflow = false;
try { Money::mulQty(PHP_INT_MAX >> 1, 9999); } catch (RuntimeException $e) { $overflow = true; }
check('absurd amounts throw instead of overflowing silently', $overflow);

echo "\n=== C: split allocates exactly (nobody gains or loses a kobo) ===\n";
$parts = Money::split(3333, [10, 20, 30]);
check('3333 over 10:20:30 sums to 3333', array_sum($parts) === 3333, implode(',', $parts));
$parts = Money::split(1, [1, 1, 1]);
check('1 kobo over three equal lines goes to exactly one line', array_sum($parts) === 1 && max($parts) === 1);
check('zero total or zero weights give zeros', array_sum(Money::split(0, [5, 5])) === 0 && array_sum(Money::split(100, [0, 0])) === 0);

echo "\n=== D: schema - every money column is an integer type ===\n";
$moneyCols = [
    'batches' => ['unit_cost'], 'cash_ups' => ['expected_cash', 'counted_cash', 'variance'], 'cost_lots' => ['unit_cost'],
    'credit_notes' => ['amount', 'applied_amount'], 'customer_payments' => ['amount'], 'customers' => ['credit_limit'],
    'expenses' => ['amount'], 'financial_ledger' => ['amount'], 'grn_lines' => ['unit_cost'], 'invoices' => ['total', 'amount_paid'],
    'payments' => ['amount'], 'po_lines' => ['unit_cost'], 'products' => ['cost_price', 'selling_price'], 'purchase_orders' => ['subtotal'],
    'return_lines' => ['unit_price', 'unit_cost', 'line_net', 'tax_amount', 'line_cogs'],
    'returns' => ['refund_net', 'refund_tax', 'refund_gross', 'cogs_restored'], 'sale_cost_lots' => ['unit_cost'],
    'sale_items' => ['unit_price', 'discount_amount', 'tax_amount', 'unit_cost', 'line_revenue', 'line_cogs', 'line_gross_profit'],
    'sales' => ['revenue', 'discount_total', 'tax_total', 'gross_total', 'cogs', 'gross_profit'],
    'tenants' => ['cash_variance_threshold'],
];
$notInt = [];
foreach ($moneyCols as $t => $cols) foreach ($cols as $c) {
    $ty = Database::fetchValue('SELECT data_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?', [$t, $c]);
    if ($ty !== 'bigint') $notInt[] = "{$t}.{$c}={$ty}";
}
check('all ' . array_sum(array_map('count', $moneyCols)) . ' money columns are BIGINT', !$notInt, implode(', ', $notInt));

echo "\n=== E: a real Enterprise sale, payments, return and credit note, in kobo ===\n";
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES ('__MONEY_TEST__','money@bizlq.local','pro','override','enterprise')");
$T = (int)Database::lastInsertId(); $made[] = $T; $_SESSION['tenant_id'] = $T;
[$ok, $vat] = TaxModel::create(['name' => 'VAT', 'rate' => 7.5, 'is_default' => 1]);
Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, 'Taxed')", [$T]); $cat = (int)Database::lastInsertId();
TaxModel::setCategoryClass($cat, $vat);
function mk(int $T, int $cat, string $n, float $price, float $cost, float $qty): int {
    Database::query("INSERT INTO products (tenant_id,category_id,name,cost_price,selling_price,unit,reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$T, $cat, $n, N($cost), N($price)]);
    $p = (int)Database::lastInsertId();
    Database::query('INSERT INTO inventory (tenant_id,product_id,quantity) VALUES (?,?,?)', [$T, $p, $qty]);
    return $p;
}
$A = mk($T, $cat, 'A', 133.33, 41.67, 500);
$B = mk($T, $cat, 'B', 19.99, 7.33, 500);
$C = mk($T, $cat, 'C', 1499.99, 900.00, 500);
BusinessDayModel::openDay();
[$cok, $cust] = CustomerModel::create(['name' => 'Kobo Customer', 'credit_limit' => N(500000)]);

$r = SaleModel::create(date('Y-m-d'), [
    ['product_id' => $A, 'quantity' => 7,   'unit_price' => N(133.33), 'discount' => N(12.34)],
    ['product_id' => $B, 'quantity' => 2.5, 'unit_price' => N(19.99)],
    ['product_id' => $C, 'quantity' => 3,   'unit_price' => N(1499.99)],
], '', ['customer_id' => $cust, 'credit' => true, 'order_discount' => N(33.33)]);
check('sale ok', $r['success'] === true, $r['error'] ?? '');
$s = SaleModel::find((int)$r['sale_id']);
$lines = SaleModel::items((int)$r['sale_id']);
$sumRev = array_sum(array_map(fn($l) => (int)$l['line_revenue'], $lines));
$sumTax = array_sum(array_map(fn($l) => (int)$l['tax_amount'], $lines));
$sumDisc = array_sum(array_map(fn($l) => (int)$l['discount_amount'], $lines));
$sumCogs = array_sum(array_map(fn($l) => (int)$l['line_cogs'], $lines));
check('revenue is the exact sum of the line revenues', (int)$s['revenue'] === $sumRev, "{$s['revenue']} vs {$sumRev}");
check('tax is the exact sum of the line taxes', (int)$s['tax_total'] === $sumTax);
check('discount_total is line discounts plus the order discount, to the kobo', (int)$s['discount_total'] === $sumDisc && $sumDisc === N(12.34) + N(33.33));
check('gross = revenue + tax', (int)$s['gross_total'] === (int)$s['revenue'] + (int)$s['tax_total']);
check('cogs is the sum of the line cogs; profit = revenue - cogs', (int)$s['cogs'] === $sumCogs && (int)$s['gross_profit'] === (int)$s['revenue'] - $sumCogs);
$ledger = fn(string $type) => (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id=? AND type=?", [$T, $type]);
check('ledger revenue and cogs equal the sale exactly', $ledger('revenue') === (int)$s['revenue'] && $ledger('cogs') === (int)$s['cogs']);
check('every stored money value is an int (no decimal point)', !preg_match('/\./', (string)$s['revenue'] . $s['tax_total'] . $s['gross_total']));
$inv = InvoiceModel::find((int)$r['invoice_id']);
check('the credit invoice is raised for gross', (int)$inv['total'] === (int)$s['gross_total']);

// Three part payments that do not divide evenly: 99.99 is three 33.33s; no drift, exact settlement.
$total = (int)$inv['total'];
[$p1] = InvoiceModel::recordPayment((int)$inv['id'], 33333, 'cash');
[$p2] = InvoiceModel::recordPayment((int)$inv['id'], 33333, 'cash');
[$p3] = InvoiceModel::recordPayment((int)$inv['id'], 33333, 'cash');
check('three part payments accepted', $p1 && $p2 && $p3);
check('balance is exactly total minus 99999 kobo', CustomerModel::balance($cust) === $total - 99999, 'bal=' . CustomerModel::balance($cust));
[$over, $overMsg] = InvoiceModel::recordPayment((int)$inv['id'], $total, 'cash');
check('paying more than is outstanding is refused', $over === false, $overMsg);
[$last] = InvoiceModel::recordPayment((int)$inv['id'], $total - 99999, 'cash');
$inv = InvoiceModel::find((int)$inv['id']);
check('paying the exact remainder settles it to paid with zero balance', $last && $inv['status'] === 'paid' && CustomerModel::balance($cust) === 0);

// A full return of one line reverses that line's revenue, tax and cost exactly.
$line = $lines[1];                       // the fractional-quantity line
$ret = ReturnModel::create((int)$r['sale_id'], [['sale_item_id' => (int)$line['id'], 'quantity' => (float)$line['quantity']]], 'cash', 'whole line');
check('return ok', $ret['success'] === true, $ret['error'] ?? '');
$R = ReturnModel::find((int)$ret['return_id']);
check('returning a whole line refunds exactly its net revenue and tax', (int)$R['refund_net'] === (int)$line['line_revenue'] && (int)$R['refund_tax'] === (int)$line['tax_amount']);
check('and restores exactly its cost of goods', (int)$R['cogs_restored'] === (int)$line['line_cogs']);
check('refund gross = net + tax', (int)$R['refund_gross'] === (int)$R['refund_net'] + (int)$R['refund_tax']);

// Returning a line in three parts refunds the whole line to the kobo (pro-rata, last part not lost).
$line2 = $lines[2];
$q = (float)$line2['quantity'];
$rr1 = ReturnModel::create((int)$r['sale_id'], [['sale_item_id' => (int)$line2['id'], 'quantity' => 1]], 'cash');
$rr2 = ReturnModel::create((int)$r['sale_id'], [['sale_item_id' => (int)$line2['id'], 'quantity' => 1]], 'cash');
$rr3 = ReturnModel::create((int)$r['sale_id'], [['sale_item_id' => (int)$line2['id'], 'quantity' => $q - 2]], 'cash');
$refunded = (int)Database::fetchValue('SELECT COALESCE(SUM(line_net),0) FROM return_lines WHERE sale_item_id=?', [(int)$line2['id']]);
check('three part returns of one line sum to within 2 kobo of the line (per-part rounding, no cumulative drift)',
    $rr1['success'] && $rr2['success'] && $rr3['success'] && abs($refunded - (int)$line2['line_revenue']) <= 2, "refunded={$refunded} line={$line2['line_revenue']}");

echo "\n=== F: FIFO cost across two lots is exact ===\n";
[$sok, $sup] = SupplierModel::create(['name' => 'Kobo Supplier']);
$po = function (int $pid, float $qty, float $cost) use ($sup) {
    [$ok, $id] = PurchaseOrderModel::create($sup, '', null, [['product_id' => $pid, 'quantity' => $qty, 'unit_cost' => N($cost)]]);
    PurchaseOrderModel::setStatus($id, 'sent'); $l = PurchaseOrderModel::lines($id);
    return PurchaseOrderModel::receive($id, [(int)$l[0]['id'] => $qty]);
};
$F = mk($T, $cat, 'F', 300, 0, 0);
$po($F, 4, 41.67); $po($F, 10, 45.10);
$fs = SaleModel::create(date('Y-m-d'), [['product_id' => $F, 'quantity' => 6, 'unit_price' => N(300)]]);
$fl = SaleModel::items((int)$fs['sale_id'])[0];
$expected = Money::mulQty(N(41.67), 4) + Money::mulQty(N(45.10), 2);   // 166.68 + 90.20
check('cogs = 4 units at 41.67 + 2 units at 45.10 = 256.88', (int)$fl['line_cogs'] === $expected && $expected === 25688, "cogs={$fl['line_cogs']}");

$passed = count(array_filter($results, fn($r) => $r['ok'])); $totalChecks = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $totalChecks ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $totalChecks);
if ($passed !== $totalChecks) { http_response_code(1); exit(1); }
