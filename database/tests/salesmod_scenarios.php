<?php
// Gate: Sales rules (RV-04, RV-07, RV-12, RV-13, F-049, idempotent submit).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

if (($argv[1] ?? '') === 'child') {
    $_SESSION['tenant_id'] = (int)$argv[2]; $_SESSION['user_id'] = (int)$argv[3];
    $r = SaleModel::create(date('Y-m-d'), [['product_id' => (int)$argv[4], 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_id' => (int)$argv[5], 'credit' => true]);
    echo json_encode($r['success'] ? 'ok' : $r['error']); exit(0);
}

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
Database::query("INSERT INTO tax_classes (tenant_id, name, rate, kind, is_default, is_active) VALUES (?, 'VAT', 7.5, 'standard', 1, 1)", [$T]);
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Sale cat']);
$cat = (int)Database::lastInsertId();
$mk = function (string $n, int $cost, int $price) use ($T, $cat) {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, ?, ?, 'x')", [$T, $cat, $n, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::beginTransaction(); InventoryModel::postMovement($p, 100, 'purchase', null, 'stock', $T, null, $cost); Database::commit();
    return $p;
};
$p = $mk('Sale item', 5000, 10000);
BusinessDayModel::openDay();
$sale = fn(array $lines, array $opts = []) => SaleModel::create(date('Y-m-d'), $lines, '', $opts);
$as = function (string $role) use ($users, $T) { $_SESSION['user_id'] = (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$users[$role]]); $_SESSION['tenant_id'] = $T; Permission::flush(); };

echo "\n=== S1: VAT added or included (RV-07) ===\n";
$a = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]]);
$ra = Database::fetchOne('SELECT revenue, tax_total, gross_total FROM sales WHERE id = ?', [$a['sale_id']]);
check('the default class adds 7.5% on top of N100', $ra === ['revenue' => 10000, 'tax_total' => 750, 'gross_total' => 10750], json_encode($ra));
Database::query('UPDATE tenants SET vat_inclusive = 1 WHERE id = ?', [$T]);
$b = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10750]]);
$rb = Database::fetchOne('SELECT revenue, tax_total, gross_total FROM sales WHERE id = ?', [$b['sale_id']]);
check('with prices including VAT the customer pays the shelf price exactly', $rb === ['revenue' => 10000, 'tax_total' => 750, 'gross_total' => 10750], json_encode($rb));
Database::query('UPDATE tenants SET vat_inclusive = 0 WHERE id = ?', [$T]);

echo "\n=== S2: tenders and idempotent submit (RV-04) ===\n";
$c = $sale([['product_id' => $p, 'quantity' => 2, 'unit_price' => 10000]], ['payments' => [['method' => 'cash', 'amount' => 10000], ['method' => 'pos', 'amount' => 11500]]]);
$pm = Database::fetchValue('SELECT payment_method FROM sales WHERE id = ?', [$c['sale_id']]);
check('a split payment is stored per tender', $c['success'] && $pm === 'split' && (int)Database::fetchValue('SELECT COUNT(*) FROM sale_payments WHERE sale_id = ?', [$c['sale_id']]) === 2, (string)($c['error'] ?? $pm));
$bad = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['payments' => [['method' => 'cash', 'amount' => 5]]]);
check('payments that do not add up to the total are refused', !$bad['success'] && str_contains($bad['error'], 'add up'));
$k = bin2hex(random_bytes(8));
$d1 = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['idem_key' => $k]);
$d2 = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['idem_key' => $k]);
check('submitting twice with one key records one sale', $d1['success'] && $d2['success'] && $d1['sale_id'] === $d2['sale_id'] && !empty($d2['duplicate']) && (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE idem_key = ?', [$k]) === 1);

echo "\n=== S3: limits and below-cost (RV-12) ===\n";
$as('Cashier');
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 100]]);
check('a Cashier cannot give a discount', !$r['success'] && str_contains($r['error'], 'discounts'), (string)($r['error'] ?? ''));
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 9000]]);
check('a Cashier cannot change a price', !$r['success'] && str_contains($r['error'], 'selling price'), (string)($r['error'] ?? ''));
$as('Manager');
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 1000]]);
check('a Manager may give 10%', $r['success'], (string)($r['error'] ?? ''));
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 1100]]);
check('...but not 11% (refused, no PIN)', !$r['success'] && str_contains($r['error'], 'over your limit'), (string)($r['error'] ?? ''));
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 3000]], ['order_discount' => 0]);
check('a bigger line discount is refused too', !$r['success']);
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['order_discount' => 1200]);
check('an order discount over the limit is refused', !$r['success']);
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000, 'discount' => 10000]]);
check('a 100% discount must be marked as a free item', !$r['success']);
$as('Owner');
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 100]]);
check('below cost by the Owner is allowed and audited', $r['success'] && (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'sale.below_cost_override'", [$T]) === 1, (string)($r['error'] ?? ''));
$as('Manager');
$mgrCan = Permission::can('sales.below_cost');
check('the Manager role has the below-cost ability by default', $mgrCan);

echo "\n=== S4: credit limit (RV-13) ===\n";
$as('Owner');
[$ok, $cust] = CustomerModel::create(['name' => 'Limited', 'credit_limit' => 20000]);
$r = $sale([['product_id' => $p, 'quantity' => 3, 'unit_price' => 10000]], ['customer_id' => $cust, 'credit' => true]);
check('a credit sale over the limit is refused', !$r['success'] && str_contains($r['error'], 'credit limit'), (string)($r['error'] ?? ''));
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['customer_id' => $cust, 'credit' => true]);
check('one inside the limit is fine', $r['success']);
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['customer_id' => $cust, 'credit' => true]);
check('the next one takes the customer over (balance counts)', !$r['success']);
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['customer_id' => $cust, 'credit' => true, 'credit_override' => true]);
check('an explicit override by someone allowed is accepted and audited', $r['success'] && (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'sale.credit_override'", [$T]) === 1, (string)($r['error'] ?? ''));

echo "\n=== S5: F-049, the order discount never makes a line negative ===\n";
unset($_SESSION['user_id']);
$lines = []; foreach ([1, 1, 1, 1, 1] as $i) $lines[] = ['product_id' => $p, 'quantity' => 1, 'unit_price' => 1];
$r = $sale($lines, ['order_discount' => 4]);
$disc = array_map('intval', array_column(Database::fetchAll('SELECT discount_amount FROM sale_items WHERE sale_id = ? ORDER BY id', [$r['sale_id']]), 'discount_amount'));
check('five 1-kobo lines with a 4-kobo discount split as 1,1,1,1,0', $r['success'] && min($disc) >= 0 && array_sum($disc) === 4 && $disc === [1, 1, 1, 1, 0], json_encode($disc));

echo "
=== S6: Wave D review findings ===
";
$as('Owner');
$ownerId = (int)$_SESSION['user_id'];
[$ok, $cust2] = CustomerModel::create(['name' => 'Racer', 'credit_limit' => 15000]);
$pipes = []; $procs = [];
for ($k = 0; $k < 4; $k++) $procs[$k] = proc_open([PHP_BINARY, __FILE__, 'child', (string)$T, (string)$ownerId, (string)$p, (string)$cust2], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$k], null, array_merge(getenv(), ['IMS_TEST_DB' => DB_NAME]));
$oks = 0; foreach ($procs as $k => $pr) { $ln = preg_split('/\R/', trim((string)stream_get_contents($pipes[$k][1]))); if (json_decode((string)end($ln), true) === 'ok') $oks++; proc_close($pr); }
$owed = (int)Database::fetchValue("SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices WHERE customer_id = ?", [$cust2]);
check('four parallel credit sales cannot pass the credit limit of one customer', $oks === 1 && $owed <= 15000 + 750, "ok={$oks} owed={$owed}");

[$ok, $cust3] = CustomerModel::create(['name' => 'Unpaid', 'credit_limit' => 0]);
$cs = $sale([['product_id' => $p, 'quantity' => 2, 'unit_price' => 10000]], ['customer_id' => $cust3, 'credit' => true]);
$si3 = Database::fetchOne('SELECT id FROM sale_items WHERE sale_id = ?', [$cs['sale_id']]);
$r = ReturnModel::create((int)$cs['sale_id'], [['sale_item_id' => $si3['id'], 'quantity' => 1]], 'cash', 'x', $T);
check('an unpaid credit sale cannot be refunded in cash', !$r['success'] && str_contains($r['error'], 'credit note'), (string)($r['error'] ?? ''));
$r = ReturnModel::create((int)$cs['sale_id'], [['sale_item_id' => $si3['id'], 'quantity' => 1]], 'credit_note', 'x', $T);
check('...a credit note is fine', $r['success'], (string)($r['error'] ?? ''));

Database::query("INSERT INTO product_uoms (tenant_id, product_id, name, factor) VALUES (?, ?, 'Carton', 12)", [$T, $p]);
$carton = (int)Database::lastInsertId();
$as('Cashier');
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 30000, 'uom_id' => $carton]]);
check('a carton sold far below list is refused like a single unit', !$r['success'] && str_contains($r['error'], 'selling price'), (string)($r['error'] ?? ''));
$r = $sale([['product_id' => $p, 'quantity' => 0, 'unit_price' => 10000]]);
check('an empty or zero-quantity basket makes no sale', !$r['success'] && str_contains($r['error'], 'at least one'));
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['customer_id' => $cust3, 'credit' => true]);
check('a Cashier holds credit.sell by default, so a credit sale is allowed', $r['success'], (string)($r['error'] ?? ''));

$as('Manager');
Database::query("DELETE rp FROM role_permissions rp JOIN permissions pp ON pp.id = rp.permission_id JOIN roles r ON r.id = rp.role_id WHERE r.tenant_id = ? AND r.name = 'Manager' AND pp.`key` IN ('returns.writeoff', 'credit.sell', 'credit.override')", [$T]);
Permission::flush();
$wo = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]]);
$wi = Database::fetchOne('SELECT id FROM sale_items WHERE sale_id = ?', [$wo['sale_id']]);
$r = ReturnModel::create((int)$wo['sale_id'], [['sale_item_id' => $wi['id'], 'quantity' => 1, 'write_off' => true]], 'cash', 'x', $T);
check('a role without returns.writeoff cannot write off', !$r['success'] && str_contains($r['error'], 'write off'), (string)($r['error'] ?? ''));
$r = $sale([['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], ['customer_id' => $cust3, 'credit' => true]);
check('a role without credit.sell cannot sell on credit', !$r['success'] && str_contains($r['error'], 'credit'), (string)($r['error'] ?? ''));

$as('Owner');
Database::query('UPDATE tenants SET vat_inclusive = 1 WHERE id = ?', [$T]);
$ib = $sale([['product_id' => $p, 'quantity' => 3, 'unit_price' => 334]]);
$ii = Database::fetchOne('SELECT id, line_revenue, tax_amount FROM sale_items WHERE sale_id = ?', [$ib['sale_id']]);
$gross = (int)$ii['line_revenue'] + (int)$ii['tax_amount'];
$refunds = [];
for ($k = 0; $k < 3; $k++) { $rr = ReturnModel::create((int)$ib['sale_id'], [['sale_item_id' => $ii['id'], 'quantity' => 1]], 'cash', 'third', $T); $refunds[] = (int)Database::fetchValue('SELECT refund_gross FROM `returns` WHERE id = ?', [$rr['return_id']]); }
check('inclusive-mode thirds refund the gross exactly, each within a kobo of a third', array_sum($refunds) === $gross && max($refunds) - min($refunds) <= 1, json_encode([$refunds, $gross]));
Database::query('UPDATE tenants SET vat_inclusive = 0 WHERE id = ?', [$T]);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
