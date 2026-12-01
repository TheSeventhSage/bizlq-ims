<?php
// Moved pages: invoice print, customer JSON, credit days, order confirm, API tokens.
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
    foreach (['api_tokens', 'orders', 'invoice_payments', 'invoices', 'sale_items', 'sales', 'customers', 'financial_ledger'] as $t) {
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
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
