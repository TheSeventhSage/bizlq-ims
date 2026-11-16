<?php
// Gate: the Wave A review findings, each fixed and checked over HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
Database::query("UPDATE tenants SET plan_expires_at = NULL, trial_ends_at = NOW() + INTERVAL 10 DAY WHERE id = ?", [$T]);
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Fix cat']);
$cat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Probe item', 4321, 9900, 'pieces')", [$T, $cat]);
$pid = (int)Database::lastInsertId();
Database::query('INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?, ?, 5)', [$T, $pid]);

BusinessDayModel::openDay();
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']); $jm = login($port, $users['Manager']); $jc = login($port, $users['Cashier']); $ja = login($port, $users['Accountant']);

echo "\n=== WA-1: page checks follow the approved roles ===\n";
$bad = [];
foreach (['customers.php', 'cash_up.php', 'batches.php'] as $page) { $st = http($port, 'GET', '/' . $page, $jc)['status']; if ($st !== 200) $bad[] = "{$page} {$st}"; }
check('a Cashier opens Customers, Cash-up and Batches, as plan 3.5 grants', !$bad, implode(', ', $bad));
check('a Manager opens Tax Classes', http($port, 'GET', '/tax-classes', $jm)['status'] === 200);
check('an Accountant is still refused Users (403)', http($port, 'GET', '/users.php', $ja)['status'] === 403);

echo "\n=== WA-2: no cost or profit without financials.view ===\n";
$inv = http($port, 'GET', '/inventory.php', $jc)['body'];
check('Cashier inventory list shows no cost or value', str_contains($inv, 'Probe item') && !str_contains($inv, 'Cost price') && !str_contains($inv, 'inventory value') && !str_contains($inv, '43.21'));
$csv = http($port, 'GET', '/inventory.php?export=csv', $jc)['body'];
check('Cashier inventory CSV has no cost columns', str_contains($csv, 'Probe item') && !str_contains($csv, 'Cost price') && !str_contains($csv, '43.21'));
$ajax = json_decode(http($port, 'GET', "/sales.php?ajax=product&pid={$pid}", $jc)['body'], true);
check('Cashier product lookup returns no cost', is_array($ajax) && array_key_exists('cost_price', $ajax) && $ajax['cost_price'] === null, json_encode($ajax));
$find = fn($jar) => json_decode(http($port, 'GET', '/sales.php?ajax=search&q=Probe', $jar)['body'], true)['items'][0] ?? [];
$new = http($port, 'GET', '/sales.php?action=new', $jc)['body'];
check('the sale screen source carries no cost for a Cashier', ($find($jc)['name'] ?? '') === 'Probe item' && ($find($jc)['cost'] ?? null) === 0 && !str_contains($new, '4321') && !str_contains($new, 'Gross Profit'));
check('the Owner still sees cost on both', str_contains(http($port, 'GET', '/inventory.php', $jo)['body'], 'Cost price') && ($find($jo)['cost'] ?? null) === 4321);

Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, '=1+1', 1, 2, 'pieces')", [$T, $cat]);
$evil = http($port, 'GET', '/inventory.php?export=csv', $jo)['body'];
check('every CSV export neutralises spreadsheet formulas', str_contains($evil, "'=1+1") && !preg_match('/^=1\+1/m', $evil));

check('a Cashier holds orders.manage by default and opens the Orders page', http($port, 'GET', '/orders.php', $jc)['status'] === 200);
check('an Accountant still does not (403)', http($port, 'GET', '/orders.php', $ja)['status'] === 403);

echo "\n=== WA-3: menu matches access ===\n";
$aMenu = http($port, 'GET', '/index.php', $ja)['body'];
check('the Accountant menu has no Products link (no products.view)', !preg_match('#href="[^"]*/products"#', $aMenu));
check('the Owner menu links to Settings', (bool)preg_match('#href="[^"]*/settings"#', http($port, 'GET', '/index.php', $jo)['body']));

echo "\n=== WA-4: settings messages in naira ===\n";
$sp = http($port, 'GET', '/settings', $jo);
$r = http($port, 'POST', '/settings', $jo, ['csrf_token' => token($sp['body']), 'cash__variance_threshold' => '999999999']);
check('an over-limit amount is explained in naira, not kobo', $r['status'] === 422 && str_contains($r['body'], '₦') && !str_contains($r['body'], 'kobo'));

echo "\n=== WA-5: expired business ===\n";
Database::query("UPDATE tenants SET plan = 'pro', plan_expires_at = NOW() - INTERVAL 1 DAY, trial_ends_at = NULL WHERE id = ?", [$T]);
$d0 = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'permission.denied'", [$T]);
$r = http($port, 'GET', '/index.php', $jc);
check('staff see a plan-ended notice, not a refusal loop', $r['status'] === 402 && str_contains($r['body'], 'plan has ended') && $r['location'] === '');
check('...and no refusal is recorded for it', (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'permission.denied'", [$T]) === $d0);
check('the Owner is still sent to the payment page', str_contains(http($port, 'GET', '/index.php', $jo)['location'], 'upgrade.php'));
Database::query("UPDATE tenants SET plan_expires_at = NULL, trial_ends_at = NOW() + INTERVAL 10 DAY WHERE id = ?", [$T]);

echo "\n=== WA-6: sign-in after an idle timeout ===\n";
$jx = tempnam(sys_get_temp_dir(), 'jar');
http($port, 'POST', '/login.php', $jx, ['username' => $users['Manager'], 'password' => 'pw-123456', 'csrf_token' => ims_login_token($port, $jx)]);
$sid = preg_match('/IMS_SESSION\s+(\S+)/', (string)file_get_contents($jx), $m) ? $m[1] : '';
$file = rtrim((string)(ini_get('session.save_path') ?: sys_get_temp_dir()), '/\\') . DIRECTORY_SEPARATOR . 'sess_' . $sid;
$aged = $sid !== '' && is_file($file) && file_put_contents($file, preg_replace('/last_activity\|i:\d+;/', 'last_activity|i:1000;', (string)file_get_contents($file))) !== false;
$tok = ims_login_token($port, $jx);
$r = http($port, 'POST', '/login.php', $jx, ['username' => $users['Manager'], 'password' => 'pw-123456', 'csrf_token' => $tok]);
check('the first sign-in after a timeout works', $aged && in_array($r['status'], [302, 303], true) && !str_contains($r['location'], 'login.php'), "aged={$aged} status {$r['status']} to {$r['location']}");

echo "\n=== WA-7: odd addresses ===\n";
check('invoice_print.php without an id is a 404, not a 500', http($port, 'GET', '/invoice_print.php', $jo)['status'] === 404);
stopTestServer($proc);

echo "\n=== WA-8: migration 043 keeps custom till roles and legacy owners ===\n";
Database::query("INSERT INTO roles (tenant_id, name, is_system) VALUES (?, 'Till only', 0)", [$T]);
$tillRole = (int)Database::lastInsertId();
Database::query("INSERT INTO role_permissions (tenant_id, role_id, permission_id) SELECT ?, ?, id FROM permissions WHERE `key` = 'sales.record'", [$T, $tillRole]);
Database::query("INSERT INTO users (tenant_id, role, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, 'tenant_admin', NULL, 1, ?, ?, 1, 'x')", [$T, 'legacy_' . uniqid(), uniqid() . '@t.test']);
$legacy = (int)Database::lastInsertId();
$pdo = Database::getInstance();
ob_start(); require __DIR__ . '/../migrations/043_role_gaps.php'; ob_end_clean();
$keys = array_column(Database::fetchAll('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? ORDER BY 1', [$tillRole]), 'key');
check('a custom till role keeps products, stock and orders', !array_diff(['orders.manage', 'products.view', 'sales.record', 'stock.view'], $keys), implode(',', $keys));
check('a legacy tenant_admin gets the Owner role', (int)Database::fetchValue('SELECT role_id FROM users WHERE id = ?', [$legacy]) === (int)Database::fetchValue("SELECT id FROM roles WHERE tenant_id = ? AND name = 'Owner'", [$T]));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
