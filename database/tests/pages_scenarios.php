<?php
// Moved pages: invoices, customers, orders, tokens, money, reports, buying, sales.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function setSetting(int $t, string $key, mixed $value): void {
    Database::query("INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, ?, ?, NOW()) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [$t, $key, json_encode($value)]);
}
function cspOf(array $r): string { return preg_match('/^Content-Security-Policy:\s*(.+)$/mi', $r['head'], $m) ? trim($m[1]) : ''; }

[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
register_shutdown_function(function () use ($T) {
    foreach (['payments', 'grn_lines', 'goods_receipts', 'po_lines', 'purchase_orders', 'expense_categories', 'expenses', 'cash_movements', 'cash_up_approvals', 'cash_ups', 'suppliers', 'api_tokens', 'orders', 'invoice_payments', 'invoices', 'sale_items', 'sales', 'customers', 'financial_ledger'] as $t) {
        try { Database::query("DELETE FROM `{$t}` WHERE tenant_id = ?", [$T]); } catch (Throwable) {}
    }
});
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Pages cat']);
$cat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Pages item', 100, 200, 'pieces')", [$T, $cat]);
$P = (int)Database::lastInsertId();
Database::beginTransaction(); InventoryModel::postMovement($P, 50, 'purchase', null, 's', $T, null, 100); Database::commit();
BusinessDayModel::openDay();
$today = date('Y-m-d');
[, $cust] = CustomerModel::create(['name' => 'Pages Buyer', 'email' => 'buyer@pages.test', 'credit_limit' => 10000000]);

echo "\n=== A: credit days set the due date ===\n";
$dueOf = fn(array $s) => (string)Database::fetchValue('SELECT due_date FROM invoices WHERE sale_id = ?', [$s['sale_id']]);
$plus = fn(int $d) => (new DateTimeImmutable($today))->modify("+{$d} days")->format('Y-m-d');
$s1 = SaleModel::create($today, [['product_id' => $P, 'quantity' => 1, 'unit_price' => 200]], '', ['customer_id' => $cust, 'credit' => true]);
check('a credit sale with no due date is due in 30 days by default', $s1['success'] && $dueOf($s1) === $plus(30), $dueOf($s1));
setSetting($T, 'customers.credit_days', 7);
$s2 = SaleModel::create($today, [['product_id' => $P, 'quantity' => 1, 'unit_price' => 200]], '', ['customer_id' => $cust, 'credit' => true]);
check('...and in 7 days once the business sets 7', $s2['success'] && $dueOf($s2) === $plus(7), $dueOf($s2));
$s3 = SaleModel::create($today, [['product_id' => $P, 'quantity' => 1, 'unit_price' => 200]], '', ['customer_id' => $cust, 'credit' => true, 'due_date' => $plus(3)]);
check('a due date chosen at the till is kept', $s3['success'] && $dueOf($s3) === $plus(3), $dueOf($s3));
$inv = (int)Database::fetchValue('SELECT id FROM invoices WHERE sale_id = ?', [$s1['sale_id']]);

[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']); $jc = login($port, $users['Cashier']);

echo "\n=== B: the printable invoice ===\n";
$r = http($port, 'GET', "/invoice_print.php?id={$inv}", $jo);
check('the invoice prints for the owner', $r['status'] === 200 && str_contains($r['body'], 'Pages Buyer'), "status {$r['status']}");
check('...with inline styles allowed so it survives email', str_contains(cspOf($r), "style-src 'self' 'unsafe-inline'"), cspOf($r));
$l = http($port, 'GET', '/invoices.php', $jo);
check('other pages keep the strict style policy', $l['status'] === 200 && str_contains(cspOf($l), "style-src 'self';"), cspOf($l));
check('an unknown invoice is not found', http($port, 'GET', '/invoice_print.php?id=99999999', $jo)['status'] === 404);

echo "\n=== C: adding a customer from the sale screen ===\n";
$tok = token(http($port, 'GET', '/customers.php', $jo)['body']);
$json = ['Accept: application/json'];
$r = http($port, 'POST', '/customers.php', $jo, ['csrf_token' => $tok, 'action' => 'create', 'name' => 'Quick Add', 'phone' => '08031112222'], $json);
$d = json_decode($r['body'], true);
check('a JSON create answers with the new customer', $r['status'] === 200 && ($d['ok'] ?? false) === true && ($d['customer']['name'] ?? '') === 'Quick Add', "status {$r['status']}");
$r = http($port, 'POST', '/customers.php', $jo, ['csrf_token' => $tok, 'action' => 'create', 'name' => ''], $json);
$d = json_decode($r['body'], true);
check('a bad one answers 422 with the reason', $r['status'] === 422 && ($d['ok'] ?? true) === false && ($d['error'] ?? '') !== '', "status {$r['status']}");
$r = http($port, 'POST', '/customers.php', $jo, ['csrf_token' => $tok, 'action' => 'create', 'name' => 'Form Add']);
check('the plain form still redirects back to the list', $r['status'] === 302 && str_contains($r['location'], 'customers.php'));

echo "\n=== D: cashiers confirm online orders only when allowed ===\n";
OrderModel::saveSettings($T, true, 'pages-' . substr(uniqid(), -6), '');
$o = OrderModel::place($T, ['name' => 'Ada Obi', 'phone' => '0803 123 4567', 'qty' => [$P => 1]]);
$oid = (int)Database::fetchValue('SELECT id FROM orders WHERE tenant_id = ? AND ref = ?', [$T, $o['ref'] ?? '']);
check('an order is waiting', $o['ok'] && $oid > 0);
$page = http($port, 'GET', '/orders.php', $jc);
check('by default the cashier sees Confirm', $page['status'] === 200 && str_contains($page['body'], 'value="confirm"'));
setSetting($T, 'orders.cashier_confirm', false);
$page = http($port, 'GET', '/orders.php', $jc);
check('with the switch off the cashier does not', $page['status'] === 200 && !str_contains($page['body'], 'value="confirm"'));
$r = http($port, 'POST', '/orders.php', $jc, ['csrf_token' => token($page['body']), 'action' => 'confirm', 'id' => $oid]);
$status = fn() => (string)Database::fetchValue('SELECT status FROM orders WHERE id = ?', [$oid]);
check('...and a posted confirm is refused, the order untouched', $r['status'] === 302 && $status() === 'new', $status());
$page = http($port, 'GET', '/orders.php', $jo);
$r = http($port, 'POST', '/orders.php', $jo, ['csrf_token' => token($page['body']), 'action' => 'confirm', 'id' => $oid]);
check('the owner can still confirm it', $r['status'] === 302 && str_contains($r['location'], 'sales.php') && $status() === 'confirmed', $status());

echo "\n=== E: an API token is shown once ===\n";
$page = http($port, 'GET', '/api_tokens.php', $jo);
$r = http($port, 'POST', '/api_tokens.php', $jo, ['csrf_token' => token($page['body']), 'action' => 'create', 'name' => 'Pages token', 'scopes' => 'read']);
check('creating a token redirects back', $r['status'] === 302 && str_contains($r['location'], 'api_tokens.php'));
$first = http($port, 'GET', '/api_tokens.php', $jo)['body'];
$secret = preg_match('/' . preg_quote(ApiTokenModel::PREFIX, '/') . '[0-9a-f]{48}/', $first, $m) ? $m[0] : '';
check('the next page shows the secret', $secret !== '' && (bool)Database::fetchValue('SELECT 1 FROM api_tokens WHERE tenant_id = ? AND token_hash = ?', [$T, hash('sha256', $secret)]));
check('...and the page after that does not', $secret !== '' && !str_contains(http($port, 'GET', '/api_tokens.php', $jo)['body'], $secret));
echo "\n=== F: cash in and out, blind count ===\n";
$exp = fn() => CashUpModel::expectedCash($today, $T)['expected'];
$cu = http($port, 'GET', '/cash_up.php', $jc);
check('the cashier opens the cash-up page', $cu['status'] === 200 && str_contains($cu['body'], 'Cash in and out'), "status {$cu['status']}");
$tc = token($cu['body']);
$e0 = $exp();
$r = http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'drop', 'amount' => '5000', 'note' => 'to safe']);
check('a cash drop is recorded and lowers expected cash', $r['status'] === 302 && $exp() === $e0 - 500000, (string)($exp() - $e0));
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'pay_in', 'amount' => '2000']);
check('cash put in raises it', $exp() === $e0 - 300000);
$n = fn() => (int)Database::fetchValue('SELECT COUNT(*) FROM cash_movements WHERE tenant_id = ?', [$T]);
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'supplier', 'amount' => '1000']);
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'drop', 'amount' => '0']);
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'refund', 'amount' => '100']);
check('a supplier payment with no supplier, a zero amount and an unknown kind are refused', $n() === 2, (string)$n());
Database::query("INSERT INTO suppliers (tenant_id, name) VALUES (?, 'Drawer Supplier')", [$T]);
$sup = (int)Database::lastInsertId();
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'supplier', 'amount' => '1000', 'supplier_id' => $sup]);
check('a supplier paid from the drawer is recorded against the supplier', $exp() === $e0 - 400000 && (int)Database::fetchValue("SELECT supplier_id FROM cash_movements WHERE tenant_id = ? AND kind = 'supplier'", [$T]) === $sup);
check('...and every entry is audited', (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action LIKE 'cash.%'", [$T]) === 3);
$mid = (int)Database::fetchValue("SELECT id FROM cash_movements WHERE tenant_id = ? AND kind = 'pay_in'", [$T]);
$r = http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'unmove', 'id' => $mid]);
check('a cashier cannot remove an entry', $r['status'] === 403 && $n() === 3);
$to = token(http($port, 'GET', '/cash_up.php', $jo)['body']);
http($port, 'POST', '/cash_up.php', $jo, ['csrf_token' => $to, 'action' => 'unmove', 'id' => $mid]);
check('an owner can, and expected cash follows', $n() === 2 && $exp() === $e0 - 600000);

setSetting($T, 'cash.blind_count', true);
$cu = http($port, 'GET', '/cash_up.php', $jc)['body'];
check('with blind count on the cashier does not see expected cash', !str_contains($cu, 'Expected drawer cash') && !str_contains($cu, '>Variance<'));
check('...the owner still does', str_contains(http($port, 'GET', '/cash_up.php', $jo)['body'], 'Expected drawer cash'));
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'open', 'shift' => 'default']);
$cid = (int)Database::fetchValue('SELECT id FROM cash_ups WHERE tenant_id = ? AND business_date = ?', [$T, $today]);
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'count', 'id' => $cid, 'counted_cash' => '100']);
$counted = fn() => (int)Database::fetchValue('SELECT counted_cash FROM cash_ups WHERE id = ?', [$cid]);
check('the cashier records a blind count', $counted() === 10000);
$after = http($port, 'GET', '/cash_up.php', $jc)['body'];
check('...and sees no expected figure or difference after it', !str_contains($after, 'Variance') && !str_contains($after, 'value="decide"'));
$r = http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'count', 'id' => $cid, 'counted_cash' => '999']);
check('a second blind count is refused', $r['status'] === 302 && $counted() === 10000);
$r = http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'decide', 'id' => $cid, 'decision' => 'approved']);
check('a cashier cannot finalize a count', $r['status'] === 403 && Database::fetchValue('SELECT status FROM cash_ups WHERE id = ?', [$cid]) === 'counted');
http($port, 'POST', '/cash_up.php', $jo, ['csrf_token' => $to, 'action' => 'decide', 'id' => $cid, 'decision' => 'rejected', 'reason' => 'recount']);
check('after the owner rejects it the cashier gets a recount form', str_contains(http($port, 'GET', '/cash_up.php', $jc)['body'], 'Recount drawer cash'));
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'count', 'id' => $cid, 'counted_cash' => '200']);
check('...and the recount is saved', $counted() === 20000);
http($port, 'POST', '/cash_up.php', $jo, ['csrf_token' => $to, 'action' => 'decide', 'id' => $cid, 'decision' => 'approved', 'reason' => 'ok']);
check('the owner finalizes it', Database::fetchValue('SELECT status FROM cash_ups WHERE id = ?', [$cid]) === 'approved');
$before = $n();
http($port, 'POST', '/cash_up.php', $jc, ['csrf_token' => $tc, 'action' => 'move', 'kind' => 'drop', 'amount' => '10']);
check('no cash can move on a finalized day', $n() === $before);
echo "\n=== G: expense categories and VAT on expenses ===\n";
$ex = http($port, 'GET', '/expenses.php', $jo);
check('the expenses page opens with the usual categories', $ex['status'] === 200 && count(\Ims\Modules\Finance\ExpenseCategories::active($T)) === 7 && str_contains($ex['body'], 'Expense categories'));
$te = token($ex['body']);
$post = fn(array $f, string $jar = '') => http($port, 'POST', '/expenses.php', $jar ?: $jo, ['csrf_token' => $te] + $f);
$post(['action' => 'category_add', 'name' => 'Internet']);
check('the owner adds a category', \Ims\Modules\Finance\ExpenseCategories::isActive($T, 'Internet'));
$post(['action' => 'category_add', 'name' => 'internet']);
check('...and the same name twice is refused', (int)Database::fetchValue("SELECT COUNT(*) FROM expense_categories WHERE tenant_id = ? AND name = 'Internet'", [$T]) === 1);
$exId = fn(string $d) => (int)Database::fetchValue('SELECT id FROM expenses WHERE tenant_id = ? AND description = ?', [$T, $d]);
$post(['action' => 'create', 'category' => 'Internet', 'amount' => '5000', 'expense_date' => $today, 'description' => 'router']);
check('an expense is recorded in the new category', $exId('router') > 0);
$post(['action' => 'create', 'category' => 'Made up', 'amount' => '10', 'expense_date' => $today, 'description' => 'nope']);
check('an unknown category is refused', $exId('nope') === 0);
$cat = (int)Database::fetchValue("SELECT id FROM expense_categories WHERE tenant_id = ? AND name = 'Internet'", [$T]);
$post(['action' => 'category_rename', 'id' => $cat, 'name' => 'Data and internet']);
check('renaming a category renames its past expenses', Database::fetchValue('SELECT category FROM expenses WHERE id = ?', [$exId('router')]) === 'Data and internet');
$post(['action' => 'category_hide', 'id' => $cat]);
$post(['action' => 'create', 'category' => 'Data and internet', 'amount' => '10', 'expense_date' => $today, 'description' => 'hidden cat']);
check('a hidden category cannot take new expenses', $exId('hidden cat') === 0 && !str_contains(http($port, 'GET', '/expenses.php', $jo)['body'], '<option value="Data and internet"'));
$post(['action' => 'update', 'id' => $exId('router'), 'category' => 'Data and internet', 'amount' => '6000', 'expense_date' => $today, 'description' => 'router']);
check('...but an expense already in it can still be edited', (int)Database::fetchValue('SELECT amount FROM expenses WHERE id = ?', [$exId('router')]) === 600000);
$r = $post(['action' => 'category_add', 'name' => 'Cashier cat'], $jc);
check('a cashier cannot change categories', $r['status'] === 403 && !\Ims\Modules\Finance\ExpenseCategories::isActive($T, 'Cashier cat'));

$pnl = fn() => FinancialModel::pnl($today, $today, $T)['totalExpenses'];
$vat = fn() => TaxModel::vatReport($today, $today, $T);
$led = fn(int $id) => (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND reference_type = 'expense' AND reference_id = ?", [$T, $id]);
$p0 = $pnl(); $v0 = $vat();
$post(['action' => 'create', 'category' => 'Rent', 'amount' => '10750', 'input_tax' => '750', 'tax_recoverable' => '1', 'expense_date' => $today, 'description' => 'shop rent']);
$rent = $exId('shop rent');
check('claimable VAT is left out of the cost', $pnl() - $p0 === 1000000 && $led($rent) === 1000000, (string)($pnl() - $p0));
check('...and counted as input tax on the VAT report', $vat()['input_tax'] - $v0['input_tax'] === 75000 && $vat()['parts']['expense_tax'] === 75000 && $vat()['net_payable'] === $v0['net_payable'] - 75000);
$post(['action' => 'create', 'category' => 'Fuel', 'amount' => '1075', 'input_tax' => '75', 'tax_recoverable' => '0', 'expense_date' => $today, 'description' => 'fuel no claim']);
check('VAT that cannot be claimed stays in the cost and off the report', $led($exId('fuel no claim')) === 107500 && $vat()['input_tax'] - $v0['input_tax'] === 75000);
$post(['action' => 'create', 'category' => 'Fuel', 'amount' => '100', 'input_tax' => '200', 'tax_recoverable' => '1', 'expense_date' => $today, 'description' => 'vat too big']);
check('VAT above the amount is refused', $exId('vat too big') === 0);
$post(['action' => 'update', 'id' => $rent, 'category' => 'Rent', 'amount' => '10750', 'input_tax' => '750', 'tax_recoverable' => '0', 'expense_date' => $today, 'description' => 'shop rent']);
check('turning the claim off moves the VAT back into the cost', $led($rent) === 1075000 && $vat()['input_tax'] === $v0['input_tax']);
$post(['action' => 'delete', 'id' => $rent]);
check('deleting it nets the ledger to zero', $led($rent) === 0);
echo "\n=== H: the reports page ===\n";
$bad = [];
foreach (['inventory', 'sales', 'expenses', 'movements', 'reconciliation'] as $rp) {
    $pg = http($port, 'GET', "/reports.php?report={$rp}&from={$today}&to={$today}", $jo);
    $csv = http($port, 'GET', "/reports.php?report={$rp}&from={$today}&to={$today}&export=1", $jo);
    if ($pg['status'] !== 200 || !str_contains($csv['head'], 'text/csv') || substr_count($csv['body'], "\n") < 1) $bad[] = "{$rp} {$pg['status']}";
}
check('each report opens and exports a CSV', !$bad, implode(', ', $bad));
$csv = http($port, 'GET', "/reports.php?report=expenses&from={$today}&to={$today}&export=1", $jo)['body'];
check('the expense CSV lists the expenses', str_contains($csv, 'router') && str_contains($csv, 'fuel no claim'));
check('an unknown report shows inventory', str_contains(http($port, 'GET', '/reports.php?report=nope', $jo)['body'], 'Inventory'));
check('a cashier cannot open reports', http($port, 'GET', '/reports.php', $jc)['status'] === 403);
echo "\n=== I: purchase orders ===\n";
$po = http($port, 'GET', '/purchase_orders.php?new=1', $jo);
check('the owner opens a new purchase order', $po['status'] === 200 && str_contains($po['body'], 'Pages item'));
$tp = token($po['body']);
$r = http($port, 'POST', '/purchase_orders.php', $jo, ['csrf_token' => $tp, 'action' => 'create', 'supplier_id' => $sup, 'note' => '']);
check('an order with no lines is refused', $r['status'] === 302 && str_contains($r['location'], 'new=1'));
$r = http($port, 'POST', '/purchase_orders.php', $jo, ['csrf_token' => $tp, 'action' => 'create', 'supplier_id' => $sup, 'note' => 'pages po',
    'product_id' => [$P], 'quantity' => ['5'], 'unit_cost' => ['100']]);
$poId = (int)Database::fetchValue("SELECT id FROM purchase_orders WHERE tenant_id = ? AND note = 'pages po'", [$T]);
check('an order is created and opens', $poId > 0 && str_contains($r['location'], 'id=' . $poId) && http($port, 'GET', "/purchase_orders.php?id={$poId}", $jo)['status'] === 200);
http($port, 'POST', '/purchase_orders.php', $jo, ['csrf_token' => $tp, 'action' => 'send', 'id' => $poId]);
check('it is sent', Database::fetchValue('SELECT status FROM purchase_orders WHERE id = ?', [$poId]) === 'sent');
$line = (int)Database::fetchValue('SELECT id FROM po_lines WHERE po_id = ?', [$poId]);
$q0 = (float)Database::fetchValue('SELECT SUM(quantity) FROM inventory WHERE product_id = ?', [$P]);
http($port, 'POST', '/purchase_orders.php', $jo, ['csrf_token' => $tp, 'action' => 'receive', 'id' => $poId, 'recv' => [$line => '2']]);
check('receiving 2 adds them to stock and leaves it part received', (float)Database::fetchValue('SELECT SUM(quantity) FROM inventory WHERE product_id = ?', [$P]) === $q0 + 2
    && Database::fetchValue('SELECT status FROM purchase_orders WHERE id = ?', [$poId]) === 'partial');
check('an unknown order is not found', http($port, 'GET', '/purchase_orders.php?id=99999999', $jo)['status'] === 404);
check('a cashier cannot open purchase orders', http($port, 'GET', '/purchase_orders.php', $jc)['status'] === 403);
echo "\n=== J: the till and sales ===\n";
$till = http($port, 'GET', '/sales.php?action=new', $jc);
check('the cashier opens the till with New customer', $till['status'] === 200 && str_contains($till['body'], 'data-new-customer='));
$ts = token($till['body']);
$r = http($port, 'POST', '/customers.php', $jc, ['csrf_token' => $ts, 'action' => 'create', 'name' => 'Till Walk-in', 'phone' => '08035550000', 'is_active' => 1], $json);
$d = json_decode($r['body'], true);
check('the cashier adds a customer from the till', $r['status'] === 200 && ($d['customer']['name'] ?? '') === 'Till Walk-in', "status {$r['status']}");
$found = json_decode(http($port, 'GET', '/sales.php?ajax=search&q=Pages', $jc)['body'], true);
check('the till search finds the product', in_array($P, array_map(fn($i) => (int)($i['id'] ?? 0), $found['items'] ?? []), true));
$pc = json_decode(http($port, 'GET', "/sales.php?ajax=product&pid={$P}", $jc)['body'], true);
$po2 = json_decode(http($port, 'GET', "/sales.php?ajax=product&pid={$P}", $jo)['body'], true);
check('the cashier does not see cost, the owner does', ($pc['name'] ?? '') === 'Pages item' && $pc['cost_price'] === null && $po2['cost_price'] !== null);
$cnt = fn() => (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$T]);
$n0 = $cnt();
$r = http($port, 'POST', '/sales.php', $jc, ['csrf_token' => $ts, 'action' => 'create_sale', 'payment_method' => 'cash']);
check('a sale with no items is refused', $n0 === $cnt() && str_contains($r['location'], 'action=new'));
$r = http($port, 'POST', '/sales.php', $jc, ['csrf_token' => $ts, 'action' => 'create_sale', 'payment_method' => 'cash', 'idem_key' => 'pages-' . uniqid(),
    'items' => [['product_id' => $P, 'quantity' => '2', 'unit_price' => Money::input(200)]]]);
$sid = (int)Database::fetchValue('SELECT MAX(id) FROM sales WHERE tenant_id = ?', [$T]);
check('the cashier records a sale and lands on the receipt', $cnt() === $n0 + 1 && str_contains($r['location'], 'action=receipt&id=' . $sid), $r['location']);
$rc = http($port, 'GET', "/sales.php?action=receipt&id={$sid}", $jc);
check('the receipt prints', $rc['status'] === 200 && str_contains($rc['body'], 'Sale #' . $sid));
check('the sale opens', http($port, 'GET', "/sales.php?action=view&id={$sid}", $jc)['status'] === 200);
http($port, 'POST', '/sales.php', $jc, ['csrf_token' => $ts, 'action' => 'save_note', 'sale_id' => $sid, 'note' => 'gift wrap']);
check('a note is added', str_contains((string)Database::fetchValue('SELECT notes FROM sales WHERE id = ?', [$sid]), 'gift wrap'));
$r = http($port, 'POST', '/sales.php', $jc, ['csrf_token' => $ts, 'action' => 'void', 'sale_id' => $sid]);
$st = fn() => (string)Database::fetchValue('SELECT status FROM sales WHERE id = ?', [$sid]);
check('a cashier cannot void', $r['status'] === 403 && $st() !== 'cancelled', "status {$r['status']}");
http($port, 'POST', '/sales.php', $jo, ['csrf_token' => token(http($port, 'GET', '/sales.php', $jo)['body']), 'action' => 'void', 'sale_id' => $sid]);
check('the owner voids it', $st() === 'cancelled', $st());
check('the sales list opens', http($port, 'GET', '/sales.php', $jo)['status'] === 200);
check('an unknown sale is not found', http($port, 'GET', '/sales.php?action=view&id=99999999', $jo)['status'] === 404);
echo "\n=== K: the dashboard ===\n";
$ho = http($port, 'GET', '/', $jo); $hc = http($port, 'GET', '/index.php', $jc);
check('the owner opens the dashboard at the root', $ho['status'] === 200 && str_contains($ho['body'], 'Net profit today'), "status {$ho['status']}");
check('...and the cashier at index.php without profit', $hc['status'] === 200 && str_contains($hc['body'], 'Total sales today') && !str_contains($hc['body'], 'Net profit today'));
check('signed out, the dashboard goes to sign in', str_contains(http($port, 'GET', '/', tempnam(sys_get_temp_dir(), 'jar'))['location'], 'login.php'));
Database::query("UPDATE tenants SET plan = 'free', plan_expires_at = NULL, trial_ends_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?", [$T]);
$eo = http($port, 'GET', '/', $jo); $ec = http($port, 'GET', '/index.php', $jc);
check('with the plan ended the owner is sent to plans', $eo['status'] === 302 && str_contains($eo['location'], 'upgrade.php'), "{$eo['status']} {$eo['location']}");
check('...and staff see the plan ended notice', $ec['status'] === 402 && str_contains($ec['body'], 'plan has ended'), "status {$ec['status']}");
check('...but other pages stay readable', http($port, 'GET', '/sales.php', $jc)['status'] === 200);
Database::query("UPDATE tenants SET plan = 'enterprise' WHERE id = ?", [$T]);
echo "\n=== M: paying for a plan ===\n";
$payCount = fn() => (int)Database::fetchValue('SELECT COUNT(*) FROM payments WHERE tenant_id = ?', [$T]);
check('opening the pay address goes to plans', str_contains(http($port, 'GET', '/payments/initiate.php', $jo)['location'], 'upgrade.php'));
$up = http($port, 'GET', '/upgrade.php', $jo);
Database::query("UPDATE tenants SET plan = 'free', plan_expires_at = NULL, trial_ends_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = ?", [$T]);
$n = $payCount();
$r = http($port, 'POST', '/payments/initiate.php', $jo, ['csrf_token' => token($up['body']), 'plan' => 'enterprise', 'amount' => '1']);
$pay = Database::fetchOne('SELECT * FROM payments WHERE tenant_id = ? ORDER BY id DESC LIMIT 1', [$T]);
check('an expired owner can still start a payment, priced on the server', $payCount() === $n + 1 && (int)$pay['amount'] === ENTERPRISE_PLAN_PRICE_NGN * 100 && $pay['plan'] === 'enterprise');
check('...and with the gateway down it is marked failed and goes back to plans', $pay['status'] === 'failed' && str_contains($r['location'], 'upgrade.php'));
check('a cashier cannot start a payment', http($port, 'POST', '/payments/initiate.php', $jc, ['csrf_token' => token(http($port, 'GET', '/sales.php', $jc)['body']), 'plan' => 'pro'])['status'] === 403 && $payCount() === $n + 1);
$cb = http($port, 'GET', '/payments/callback.php', $jo);
check('the return page without a payment says it could not confirm', $cb['status'] === 200 && str_contains($cb['body'], 'data-state="error"') && str_contains($cb['body'], 'pay_poll.js'));
check('its poll answers in JSON', (json_decode(http($port, 'GET', '/payments/callback.php?ajax=1&reference=' . $pay['reference'], $jo)['body'], true)['state'] ?? '') === 'error');
$ref = 'ims_' . $T . '_paid_' . substr(uniqid(), -6);
Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?, ?, 100, 'pro', 'success')", [$T, $ref]);
check('a paid reference goes to the dashboard', str_contains(http($port, 'GET', '/payments/callback.php?reference=' . $ref, $jo)['location'], 'index.php'));
Database::query("UPDATE tenants SET plan = 'enterprise' WHERE id = ?", [$T]);
check('another business reference is not confirmed', (json_decode(http($port, 'GET', '/payments/callback.php?ajax=1&reference=ims_1_x', $jo)['body'], true)['state'] ?? '') === 'error');
echo "\n=== N: the Paystack webhook ===\n";
$hook = function (string $body, string $sig) use ($port): array {
    $c = curl_init("http://127.0.0.1:{$port}/webhooks/paystack.php");
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Paystack-Signature: ' . $sig]]);
    $out = (string)curl_exec($c); $code = (int)curl_getinfo($c, CURLINFO_HTTP_CODE); curl_close($c);
    return [$code, $out];
};
$wref = 'ims_' . $T . '_hook_' . substr(uniqid(), -6);
Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?, ?, 550000, 'pro', 'pending')", [$T, $wref]);
$body = json_encode(['event' => 'charge.success', 'data' => ['reference' => $wref, 'amount' => 550000, 'currency' => 'NGN', 'status' => 'success']]);
$wst = fn() => (string)Database::fetchValue('SELECT status FROM payments WHERE reference = ?', [$wref]);
[$code] = $hook($body, 'bad-signature');
check('a webhook with a bad signature is refused and changes nothing', $code === 400 && $wst() === 'pending', "status {$code}");
[$code, $out] = $hook($body, hash_hmac('sha512', $body, PAYSTACK_SECRET_KEY));
check('a signed charge.success marks the payment paid', $code === 200 && $out === 'OK' && $wst() === 'success', "status {$code}");
[$code] = $hook($body, hash_hmac('sha512', $body, PAYSTACK_SECRET_KEY));
check('...and a repeat delivery is harmless', $code === 200 && $wst() === 'success');
check('a GET to the webhook is not allowed', http($port, 'GET', '/webhooks/paystack.php', tempnam(sys_get_temp_dir(), 'jar'))['status'] === 405);
Database::query("UPDATE tenants SET plan = 'enterprise', plan_expires_at = NULL WHERE id = ?", [$T]);
echo "\n=== L: signing in, up and out ===\n";
$fresh = fn() => tempnam(sys_get_temp_dir(), 'jar');
$jg = $fresh();
$lg = http($port, 'GET', '/login.php', $jg);
check('the sign-in page opens', $lg['status'] === 200 && str_contains($lg['body'], 'name="password"'));
check('a signed-in owner is sent on to the dashboard', str_contains(http($port, 'GET', '/login.php', $jo)['location'], 'index.php'));
$r = http($port, 'POST', '/login.php', $jg, ['csrf_token' => 'stale', 'username' => 'x', 'password' => 'y']);
check('a stale sign-in form says the page expired', $r['status'] === 200 && str_contains($r['body'], 'This page has expired'));
check('the code step without a pending sign-in goes back', str_contains(http($port, 'GET', '/login_2fa.php', $jg)['location'], 'login.php'));
$mail = 'signup-' . substr(uniqid(), -6) . '@pages.test';
register_shutdown_function(function () use ($mail) {
    $id = (int)Database::fetchValue('SELECT id FROM tenants WHERE email = ?', [$mail]);
    if ($id) foreach (['email_verifications', 'role_permissions', 'users', 'roles', 'locations', 'tenant_settings', 'tenants'] as $t) {
        try { Database::query("DELETE FROM `{$t}` WHERE " . ($t === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$id]); } catch (Throwable) {}
    }
});
$rt = token(http($port, 'GET', '/register.php', $jg)['body']);
$form = ['csrf_token' => $rt, 'business_name' => 'Signup Shop', 'username' => 'signup_' . substr(uniqid(), -6), 'email' => $mail, 'password' => 'secret-123', 'confirm_password' => 'secret-124'];
$r = http($port, 'POST', '/register.php', $jg, $form);
check('sign-up refuses passwords that do not match', $r['status'] === 200 && str_contains($r['body'], 'Passwords do not match'));
$r = http($port, 'POST', '/register.php', $jg, ['confirm_password' => 'secret-123'] + $form);
$nt = (int)Database::fetchValue('SELECT id FROM tenants WHERE email = ?', [$mail]);
check('sign-up creates the business with its Main location', $r['status'] === 302 && $nt > 0
    && (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE tenant_id = ? AND is_main = 1', [$nt]) === 1, "{$r['status']} {$r['location']}");
check('a bad verify link is refused', http($port, 'GET', '/verify_email.php?token=nope', $jg)['status'] === 400);
$vt = (string)Database::fetchValue('SELECT token FROM email_verifications WHERE tenant_id = ?', [$nt]);
$r = http($port, 'GET', '/verify_email.php?token=' . $vt, $jg);
check('the verify link signs the owner in', str_contains($r['location'], 'index.php') && http($port, 'GET', '/', $jg)['status'] === 200);
$out = http($port, 'GET', '/logout.php', $jg);
check('sign-out asks first', $out['status'] === 200 && str_contains($out['body'], 'Sign out?'));
$r = http($port, 'POST', '/logout.php', $jg, ['csrf_token' => token($out['body'])]);
check('...then signs out', $r['status'] === 303 && str_contains($r['location'], 'login.php') && str_contains(http($port, 'GET', '/', $jg)['location'], 'login.php'));
$jf = $fresh();
$r = http($port, 'POST', '/forgot_password.php', $jf, ['csrf_token' => token(http($port, 'GET', '/forgot_password.php', $jf)['body']), 'email' => 'nobody@pages.test']);
check('a reset request for an unknown email looks the same', $r['status'] === 200 && !str_contains($r['body'], 'name="email"'));
$raw = bin2hex(random_bytes(16));
$cid = (int)Database::fetchValue('SELECT id FROM users WHERE tenant_id = ? AND username = ?', [$T, $users['Cashier']]);
Database::query('INSERT INTO password_resets (tenant_id, user_id, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))', [$T, $cid, hash('sha256', $raw)]);
$rp = http($port, 'GET', '/reset_password.php?token=' . $raw, $jf);
$r = http($port, 'POST', '/reset_password.php', $jf, ['csrf_token' => token($rp['body']), 'token' => $raw, 'password' => 'new-pass-99', 'password_confirm' => 'new-pass-99']);
check('a reset link sets a new password', str_contains($r['location'], 'login.php') && password_verify('new-pass-99', (string)Database::fetchValue('SELECT password_hash FROM users WHERE id = ?', [$cid])));
check('...and works only once', !str_contains(http($port, 'GET', '/reset_password.php?token=' . $raw, $jf)['body'], 'name="password"'));
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
