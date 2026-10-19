<?php
// Gate: billing, read-only after expiry, feed links and the upgrade wizard (Wave F).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function gwBody(string $ref, int $amount, string $cur = 'NGN'): string {
    return json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref, 'amount' => $amount, 'currency' => $cur, 'status' => 'success']]);
}
[$T, $users] = roleBusiness('smb');
$_SESSION['tenant_id'] = $T;

echo "\n=== B1: payments ===\n";
$mk = function (int $amount, string $plan = 'pro') use ($T) {
    $ref = 'wf_' . bin2hex(random_bytes(5));
    Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?,?,?,?,'pending')", [$T, $ref, $amount, $plan]);
    return $ref;
};
Database::query("UPDATE tenants SET plan = 'free', plan_expires_at = NULL WHERE id = ?", [$T]);
$ref = $mk(55000000);
$r = PaymentModel::markPaid($ref, gwBody($ref, 100));
check('a charge of N1 against a N550,000 order grants nothing and fails the payment', !$r['applied'] && Database::fetchValue('SELECT plan FROM tenants WHERE id = ?', [$T]) === 'free' && Database::fetchValue('SELECT status FROM payments WHERE reference = ?', [$ref]) === 'failed');
$ref = $mk(55000000);
$r = PaymentModel::markPaid($ref, gwBody($ref, 55000000, 'USD'));
check('the wrong currency is refused too', !$r['applied']);
$ref = $mk(55000000);
$r = PaymentModel::markPaid($ref, '{"event":"charge.success"}');
check('a payload with no amount is refused', !$r['applied'] && Database::fetchValue('SELECT plan FROM tenants WHERE id = ?', [$T]) === 'free');
$ref = $mk(55000000);
$r1 = PaymentModel::markPaid($ref, gwBody($ref, 55000000));
$exp1 = Database::fetchValue('SELECT plan_expires_at FROM tenants WHERE id = ?', [$T]);
$r2 = PaymentModel::markPaid($ref, gwBody($ref, 55000000));
check('the right charge grants Pro once; a repeat changes nothing', $r1['applied'] && !$r2['applied'] && Database::fetchValue('SELECT plan_expires_at FROM tenants WHERE id = ?', [$T]) === $exp1);
$src = (string)file_get_contents(__DIR__ . '/../../src/Helpers/Paystack.php');
check('calls to the gateway have a connect and a total timeout', str_contains($src, 'CURLOPT_CONNECTTIMEOUT') && str_contains($src, 'CURLOPT_TIMEOUT'));

echo "\n=== B2: read-only after expiry (RV-19) ===\n";
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Exp cat']);
Database::query("UPDATE tenants SET plan = 'free', plan_expires_at = NULL, trial_ends_at = NOW() - INTERVAL 1 DAY WHERE id = ?", [$T]);
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']); $jc = login($port, $users['Cashier']);
$p = http($port, 'GET', '/products', $jo);
check('an expired owner can still read the records', $p['status'] === 200 && str_contains($p['body'], 'read-only'));
check('...and export them', http($port, 'GET', '/products/export', $jo)['status'] === 200);
$w = http($port, 'POST', '/categories', $jo, ['csrf_token' => token($p['body']), 'name' => 'Nope']);
check('...but a write is refused', str_contains($w['head'] . $w['body'], 'upgrade.php') && !Database::fetchValue("SELECT 1 FROM categories WHERE tenant_id = ? AND name = 'Nope'", [$T]));
$d = http($port, 'GET', '/index.php', $jo);
check('the dashboard sends the owner to the plan page', in_array($d['status'], [301, 302, 303], true) && str_contains($d['location'], 'upgrade.php'));
$d = http($port, 'GET', '/index.php', $jc);
check('staff get a plan-ended notice, not a refusal loop', $d['status'] === 402 && str_contains($d['body'], 'plan has ended'));
stopTestServer($proc);

echo "\n=== B3: sign-in and sign-out tokens ===\n";
Database::query("UPDATE tenants SET plan = 'pro', plan_expires_at = NOW() + INTERVAL 30 DAY WHERE id = ?", [$T]);
[$proc, $port] = startTestServer();
$jar = tempnam(sys_get_temp_dir(), 'jar');
$tok0 = ims_login_token($port, $jar);
http($port, 'POST', '/login.php', $jar, ['username' => $users['Owner'], 'password' => 'pw-123456', 'csrf_token' => $tok0]);
$after = token(http($port, 'GET', '/settings', $jar)['body']);
check('the form token is new after sign-in', $after !== '' && $after !== $tok0);
stopTestServer($proc);

echo "\n=== B4: feed links only for a business with sync on ===\n";
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Feed cat']);
$fc = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Feed item', 1, 2, 'x')", [$T, $fc]);
$fp = (int)Database::lastInsertId();
Database::beginTransaction(); InventoryModel::postMovement($fp, 5, 'purchase', null, 's', $T, null, 1); Database::commit();
BusinessDayModel::openDay();
$fs = SaleModel::create(date('Y-m-d'), [['product_id' => $fp, 'quantity' => 1, 'unit_price' => 2]]);
Database::query('UPDATE tenants SET crm_enabled = 0 WHERE id = ?', [$T]);
FeedModel::acknowledge(['through_id' => 0, 'links' => [['entity' => 'sale', 'entity_id' => (int)$fs['sale_id'], 'crm_customer_id' => 4242]]]);
check('an acknowledgement cannot link a business with sync off', Database::fetchValue('SELECT crm_customer_id FROM sales WHERE id = ?', [$fs['sale_id']]) === null);
Database::query('UPDATE tenants SET crm_enabled = 1 WHERE id = ?', [$T]);
FeedModel::acknowledge(['through_id' => 0, 'links' => [['entity' => 'sale', 'entity_id' => (int)$fs['sale_id'], 'crm_customer_id' => 4242]]]);
check('...and can link one with sync on', (int)Database::fetchValue('SELECT crm_customer_id FROM sales WHERE id = ?', [$fs['sale_id']]) === 4242);

echo "\n=== B5: the upgrade wizard applies its choices ===\n";
[$E] = roleBusiness('smb'); $_SESSION['tenant_id'] = $E;
Database::query("UPDATE tenants SET enterprise_eligible = 1, plan = 'pro', plan_expires_at = NOW() + INTERVAL 30 DAY WHERE id = ?", [$E]);
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$E, 'Wiz cat']);
$wc = (int)Database::lastInsertId();
Database::query("INSERT INTO tax_classes (tenant_id, name, rate, kind, is_active) VALUES (?, 'Standard VAT', 7.5, 'standard', 1)", [$E]);
$vat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Wiz item', 1, 2, 'x')", [$E, $wc]);
$wp = (int)Database::lastInsertId();
UpgradeModel::saveStage('scaffold', ['scaffold' => ['main_location_name' => 'HQ', 'operating_mode' => 'daily']]);
UpgradeModel::saveStage('enrich', ['enrichment' => ['categories' => [(string)$wc => ['tax_class' => 'standard vat', 'default_supplier' => 'Acme Ltd', 'batch_tracked' => true]]]]);
$c = UpgradeModel::commit();
check('the commit succeeds', $c['success'] === true, (string)($c['error'] ?? ''));
check('the chosen tax class is on the product', (int)Database::fetchValue('SELECT tax_class_id FROM products WHERE id = ?', [$wp]) === $vat);
check('batch tracking is switched on', (int)Database::fetchValue('SELECT is_batch_tracked FROM products WHERE id = ?', [$wp]) === 1);
check('the default supplier exists', (bool)Database::fetchValue("SELECT 1 FROM suppliers WHERE tenant_id = ? AND name = 'Acme Ltd'", [$E]));
check('the day mode chosen at upgrade is kept', Database::fetchValue('SELECT operating_mode FROM tenants WHERE id = ?', [$E]) === 'daily');
register_shutdown_function(function () use ($E) { foreach (['suppliers', 'upgrade_sessions', 'tier_snapshots'] as $t) { try { Database::query("DELETE FROM `{$t}` WHERE tenant_id = ?", [$E]); } catch (Throwable) {} } });

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
