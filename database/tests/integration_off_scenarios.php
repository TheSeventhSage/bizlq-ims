<?php
/**
 * "Integration off equals today" gate (docs/CRM-INTEGRATION-PLAN.md Sec. 9.2).
 *
 * With INTEGRATION_ENABLED false the IMS must behave exactly as it did before the integration existed, even for a
 * business whose tenants.crm_enabled is 1 (the switch is a pair, both must be on):
 *
 *   A  a sale written with phone input is byte-identical to one without: new columns NULL, no feed row, no voided_at
 *   B  customers: no feed rows
 *   C  every integration URL is a plain 404, before the database, even for a validly signed request
 *   D  the sale page carries no phone field and no lookup script; the dashboard no sync link; health no sync block;
 *      the role editor no Customers (CRM) group
 *   E  and with the switches ON the same pages DO carry them (so A to D are not passing for the wrong reason)
 *
 *   php database/tests/integration_off_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=0');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

use Bizlq\Core\Integration as Sig;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = [];
function makeTenant(string $suffix, string $tier, int $crm): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, crm_enabled) VALUES (?,?,'pro','override',?,?)", ["__OFF_TEST__ {$suffix}", "off{$suffix}@bizlq.local", $tier, $crm]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeUser(int $t, string $name): int {
    Database::query("INSERT INTO users (tenant_id, role_id, username, email, email_verified, password_hash) VALUES (?, ?, ?, ?, 1, ?)", [$t, ownerRole($t), $name, "{$name}@off.test", password_hash('pw-123456', PASSWORD_BCRYPT)]);
    return (int)Database::lastInsertId();
}
function makeProduct(int $t): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'OffCat ' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,'Off Item',5000,10000,'pieces',0)", [$t, $c]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,500)", [$t, $p]);
    return $p;
}
register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['integration_feed', 'customers', 'financial_ledger', 'sale_items', 'sales', 'stock_movements', 'opening_stock_records', 'closing_stock_records', 'business_days', 'inventory', 'products', 'categories', 'tenant_audit_log', 'users', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    try { Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'login:%'"); } catch (Throwable $e) {}
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'login:%'");

check('this process runs with the integration OFF', Crm::enabled() === false);

$T = makeTenant('flagged', 'smb', 1);                 // the business flag is on, the environment switch is off
$u = makeUser($T, 'off_user');
$P = makeProduct($T);
$_SESSION['tenant_id'] = $T; $_SESSION['user_id'] = $u; Crm::flush();
BusinessDayModel::openDay();
$today = date('Y-m-d');
$items = [['product_id' => $P, 'quantity' => 3, 'unit_price' => 10000]];

echo "\n=== A: a sale is byte-identical ===\n";
$a = SaleModel::create($today, $items, 'same note', []);
$b = SaleModel::create($today, $items, 'same note', ['customer_phone' => '08031234567', 'customer_name' => 'Ignored Person']);
check('both sales were recorded', $a['success'] === true && $b['success'] === true);
$ra = Database::fetchOne('SELECT * FROM sales WHERE id = ?', [$a['sale_id']]);
$rb = Database::fetchOne('SELECT * FROM sales WHERE id = ?', [$b['sale_id']]);
foreach (['id', 'created_at', 'receipt_number'] as $k) unset($ra[$k], $rb[$k]);
check('the sale written with phone input is identical, column for column, to the one written without', $ra === $rb);
check('the new columns are NULL on both', $rb['customer_phone'] === null && $rb['customer_name'] === null && $rb['crm_customer_id'] === null && $rb['voided_at'] === null
    && $rb['payment_method'] === 'cash' && $rb['payment_ref'] === null && $rb['order_ref'] === null);
$ia = Database::fetchAll('SELECT product_id, quantity, unit_price, line_revenue, line_cogs FROM sale_items WHERE sale_id IN (?, ?) ORDER BY sale_id', [$a['sale_id'], $b['sale_id']]);
check('and so are the lines', count($ia) === 2 && $ia[0] === $ia[1]);
check('no feed row was written', (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$T]) === 0);
SaleModel::void((int)$b['sale_id']);
check('a void changes nothing new: no voided_at, no feed row', Database::fetchValue('SELECT voided_at FROM sales WHERE id = ?', [$b['sale_id']]) === null
    && (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$T]) === 0);
check('the ledger and stock behave as always (3 sold, 3 put back by the void)', InventoryModel::getQuantity($P, $T) === 497.0 || (float)InventoryModel::getQuantity($P, $T) === 497.0);

echo "\n=== B: customers ===\n";
$TE = makeTenant('ent', 'enterprise', 1);
$_SESSION['tenant_id'] = $TE; Crm::flush();
[$ok, $cid] = CustomerModel::create(['name' => 'Acme Ltd', 'phone' => '0803 555 1212']);
CustomerModel::update($cid, ['name' => 'Acme Ltd', 'phone' => '0803 555 9999', 'is_active' => 1]);
check('creating and editing a customer writes no feed row', (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$TE]) === 0);
check('(the normalised phone is still kept: it is derived data and harmless)', CustomerModel::find($cid)['phone_e164'] === '+2348035559999');

echo "\n=== C: every integration URL is a plain 404 ===\n";
[$procOff, $portOff] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
[$procOn, $portOn] = startTestServer(['IMS_TEST_INTEGRATION' => '1']);
check('the test servers started', $portOff > 0 && $portOn > 0);
$noncesBefore = (int)Database::fetchValue('SELECT COUNT(*) FROM integration_nonces');
$secret = str_repeat('ab', 32);
foreach (['changes.php?after_id=0', 'entity.php?entity=sale&id=1', 'snapshot.php?kind=sales&tenant_id=1'] as $ep) {
    $path = '/api/internal/v1/' . $ep;
    $ch = curl_init("http://127.0.0.1:{$portOff}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => Sig::headers('k1', $secret, 'crm', 'GET', $path), CURLOPT_TIMEOUT => 5]);
    $body = curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    check("{$ep}: 404 for a validly signed request", $st === 404 && !str_contains((string)$body, '"ok"'), (string)$st);
}
foreach (['ack.php', 'sso_exchange.php', 'session.php'] as $ep) {
    $path = '/api/internal/v1/' . $ep; $body = '{}';
    $ch = curl_init("http://127.0.0.1:{$portOff}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => Sig::headers('k1', $secret, 'crm', 'POST', $path, $body), CURLOPT_TIMEOUT => 5]);
    curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    check("{$ep}: 404 for a validly signed request", $st === 404, (string)$st);
}
foreach (['/sso/authorize.php?client_id=crm&state=aaaaaaaaaaaaaaaaaaaa&redirect_uri=x', '/customer_lookup.php?phone=08031234567', '/customer_sync.php'] as $p) {
    $ch = curl_init("http://127.0.0.1:{$portOff}{$p}"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5]);
    curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    check("{$p}: 404", $st === 404, (string)$st);
}
check('the 404s are cheap: the integration tables were never touched (no nonce stored for any of those requests)',
    (int)Database::fetchValue('SELECT COUNT(*) FROM integration_nonces') === $noncesBefore);

echo "\n=== D: the pages carry nothing ===\n";
function http(int $port, string $path, ?array $post, string $jar): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $b = curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return ['status' => $st, 'body' => (string)$b];
}
$jOff = tempnam(sys_get_temp_dir(), 'offjar'); $jOn = tempnam(sys_get_temp_dir(), 'offjar');
http($portOff, '/login.php', ['username' => 'off_user', 'password' => 'pw-123456', 'csrf_token' => ims_login_token($portOff, $jOff)], $jOff);
http($portOn, '/login.php', ['username' => 'off_user', 'password' => 'pw-123456', 'csrf_token' => ims_login_token($portOn, $jOn)], $jOn);
$sale = http($portOff, '/sales.php?action=new', null, $jOff);
check('the sale page renders', $sale['status'] === 200 && str_contains($sale['body'], 'sale-form'), (string)$sale['status']);
check('...with no phone field, no name field, no lookup script', !str_contains($sale['body'], 'customer_phone') && !str_contains($sale['body'], 'customer-name') && !str_contains($sale['body'], 'crm_lookup.js'));
$dash = http($portOff, '/index.php', null, $jOff);
check('the dashboard has no Customer sync link', $dash['status'] === 200 && !str_contains($dash['body'], 'customer_sync.php'));
$health = json_decode(http($portOff, '/health.php', null, $jOff)['body'], true);
check('health.php has no crm_sync block', is_array($health) && !array_key_exists('crm_sync', $health['checks'] ?? []));
Permission::flush(); Crm::flush();
$cat = Permission::catalogue();
check('the role editor catalogue has no Customers (CRM) group and no crm.* key', !isset($cat['Customers (CRM)']) && !array_filter(array_merge(...array_values($cat)), fn($r) => str_starts_with($r['key'], 'crm.')));

echo "\n=== E: with the switches on the same things appear ===\n";
$sale = http($portOn, '/sales.php?action=new', null, $jOn);
check('the sale page has the phone and name fields and the lookup script', str_contains($sale['body'], 'name="customer_phone"') && str_contains($sale['body'], 'name="customer_name"') && str_contains($sale['body'], 'crm_lookup.js'));
check('...the script is a same-origin file (the CSP stays strict: no inline handler was added)', !preg_match('/\son(click|input|change|keyup)=/i', $sale['body']));
$dash = http($portOn, '/index.php', null, $jOn);
check('the dashboard shows the Customer sync link', str_contains($dash['body'], 'customer_sync.php'));
$panel = http($portOn, '/customer_sync.php', null, $jOn);
check('the Customer sync panel renders for the owner', $panel['status'] === 200 && str_contains($panel['body'], 'Waiting to go across'), (string)$panel['status']);
$health = json_decode(http($portOn, '/health.php', null, $jOn)['body'], true);
check('health.php reports the sync backlog', isset($health['checks']['crm_sync']['pending']));
$csp = (function () use ($portOn, $jOn) { $ch = curl_init("http://127.0.0.1:{$portOn}/sales.php?action=new"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_COOKIEFILE => $jOn]); $raw = curl_exec($ch); curl_close($ch); preg_match('/^Content-Security-Policy:\s*(.+)$/mi', (string)$raw, $m); return $m[1] ?? ''; })();
check('the Content-Security-Policy is unchanged (no unsafe-inline scripts, no eval)', str_contains($csp, "script-src 'self' 'nonce-") && !preg_match("/script-src[^;]*unsafe/", $csp));

stopTestServer($procOff); stopTestServer($procOn);
$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
