<?php
// Gate: a fixed business scenario must keep producing the same figures.
// The figures file is the yardstick for every rewrite; only correct behaviour is in it.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$goldenFile = __DIR__ . '/golden/figures.json';
$update = in_array('--update', $argv, true);
$today = date('Y-m-d');

// Scenario steps. Each wave re-points these calls at the new services; the figures must not move.
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, enterprise_eligible, tier_activated_at) VALUES ('__GOLDEN__', ?, 'enterprise', 'override', 'enterprise', 1, NOW())", ['golden' . uniqid() . '@bizlq.local']);
$T = (int)Database::lastInsertId();
setting($T, 'day.mode', 'daily');
register_shutdown_function(function () use ($T) {
    foreach (['credit_notes', 'return_lines', 'returns', 'customer_payments', 'invoices', 'customers', 'financial_ledger', 'sale_cost_lots', 'sale_batches', 'sale_items', 'sales',
              'stock_movements', 'cost_lots', 'stock_by_location', 'inventory', 'products', 'categories', 'tax_classes', 'locations', 'business_days', 'tenant_audit_log', 'integration_feed',
              'role_permissions', 'roles', 'users', 'tenants'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE " . ($tbl === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$T]); } catch (Throwable) {}
    }
});
Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, ?, ?, 1, 'x')", [$T, ownerRole($T), 'golden_' . uniqid(), uniqid() . '@golden.test']);
$U = (int)Database::lastInsertId();
$_SESSION['tenant_id'] = $T; $_SESSION['user_id'] = $U;
if (method_exists('LocationModel', 'ensureMain')) LocationModel::ensureMain($T);
BusinessDayModel::openDay();

TaxModel::create(['name' => 'VAT', 'rate' => 7.5], $T);
$vat = (int)Database::fetchValue("SELECT id FROM tax_classes WHERE tenant_id = ? AND name = 'VAT'", [$T]);
function product(int $T, string $name, int $price, int $cost, int $qty, ?int $taxClass): int
{
    Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'G ' . $name]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$T, $c, $name, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::query('INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,0)', [$T, $p]);
    Database::beginTransaction(); InventoryModel::postMovement($p, $qty, 'adjustment', null, 'Opening stock', $T); Database::commit();
    if ($taxClass) TaxModel::setProductClass($p, $taxClass, $T);
    return $p;
}
$rice  = product($T, 'Rice 50kg', 4500000, 3800000, 20, $vat);
$oil   = product($T, 'Groundnut Oil 5L', 1250000, 980000, 30, $vat);
$water = product($T, 'Pure Water bag', 30000, 18000, 200, null);
[, $cust] = CustomerModel::create(['name' => 'Golden Customer', 'phone' => '0803 555 0177', 'credit_limit' => 100000000], $T);

$s1 = SaleModel::create($today, [
    ['product_id' => $rice, 'quantity' => 2, 'unit_price' => 4500000, 'discount' => 50000],
    ['product_id' => $water, 'quantity' => 10, 'unit_price' => 30000],
], 'golden cash', ['order_discount' => 100000]);
$s2 = SaleModel::create($today, [['product_id' => $oil, 'quantity' => 4, 'unit_price' => 1250000]], 'golden credit', ['customer_id' => $cust, 'credit' => true]);
InvoiceModel::recordCustomerPayment($cust, 2000000, 'transfer', 'GOLD-1', '', $today, $T);
$oilLine = (int)Database::fetchValue('SELECT id FROM sale_items WHERE sale_id = ?', [$s2['sale_id']]);
$ret = ReturnModel::create($s2['sale_id'], [['sale_item_id' => $oilLine, 'quantity' => 1]], 'credit_note', 'golden return', $T);

// Figures, read from the tables (not through model getters).
$sale = fn(int $id) => array_map('intval', Database::fetchOne('SELECT revenue, discount_total, tax_total, gross_total, cogs, gross_profit FROM sales WHERE id = ?', [$id]));
$stock = fn(int $p) => (string)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]);
$ledger = fn(int $p) => (string)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE product_id = ?', [$p]);
$vatRep = TaxModel::vatReport($today, $today, $T);
$figures = [
    'steps_ok' => ['sale1' => (bool)$s1['success'], 'sale2' => (bool)$s2['success'], 'return' => (bool)$ret['success']],
    'sale1' => $sale((int)$s1['sale_id']),
    'sale1_lines' => array_map(fn($r) => array_map('intval', $r), Database::fetchAll('SELECT line_revenue, discount_amount, tax_amount, line_cogs FROM sale_items WHERE sale_id = ? ORDER BY id', [$s1['sale_id']])),
    'sale2' => $sale((int)$s2['sale_id']),
    'invoice' => array_map('intval', Database::fetchOne('SELECT total, amount_paid FROM invoices WHERE sale_id = ?', [$s2['sale_id']])),
    'return' => array_map('intval', Database::fetchOne('SELECT refund_net, refund_tax, refund_gross, cogs_restored FROM `returns` WHERE sale_id = ?', [$s2['sale_id']])),
    'credit_note' => array_map('intval', Database::fetchOne('SELECT amount, applied_amount FROM credit_notes WHERE tenant_id = ?', [$T]) ?? []),
    'customer_open_balance' => (int)Database::fetchValue("SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices WHERE tenant_id = ? AND status IN ('unpaid','partial')", [$T]),
    'ledger_revenue' => (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'revenue'", [$T]),
    'ledger_cogs' => (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'cogs'", [$T]),
    'stock' => ['rice' => $stock($rice), 'oil' => $stock($oil), 'water' => $stock($water)],
    'stock_equals_ledger' => $stock($rice) === $ledger($rice) && $stock($oil) === $ledger($oil) && $stock($water) === $ledger($water),
    'vat_report' => array_map(fn($v) => is_numeric($v) ? (int)$v : $v, array_filter($vatRep, fn($v, $k) => is_scalar($v) && !in_array($k, ['from', 'to'], true), ARRAY_FILTER_USE_BOTH)),
];

if ($update || !is_file($goldenFile)) {
    @mkdir(dirname($goldenFile), 0775, true);
    file_put_contents($goldenFile, json_encode($figures, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    check('golden figures written to golden/figures.json (review them by hand before committing)', true);
} else {
    $want = json_decode((string)file_get_contents($goldenFile), true);
    foreach ($want as $k => $v) check("figure '{$k}' unchanged", ($figures[$k] ?? null) === $v, ($figures[$k] ?? null) === $v ? '' : 'got ' . json_encode($figures[$k] ?? null) . ' want ' . json_encode($v));
    check('no new unrecorded figures', !array_diff_key($figures, $want));
}

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
