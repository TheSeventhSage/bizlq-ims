<?php
/**
 * Live lookup gate (docs/CRM-INTEGRATION-PLAN.md Sec. 5; rollout step 5): the sale screen's fill-in.
 *
 *   A  the local answer: count, latest name, Enterprise record wins, tenant isolation, invalid phone
 *   B  the endpoint over real HTTP: sign-in required, off means 404, rate limit
 *   C  CRM enrichment against a stub CRM that is fast, empty, slow, failing, garbage, contract-breaking and refusing
 *   D  the circuit breaker opens after three failures, stays open, closes again; a refusal does not trip it
 *   E  a sale is never affected by the CRM being down
 *
 *   php database/tests/lookup_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=1');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

use Bizlq\Core\Schema;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = []; $stubLog = sys_get_temp_dir() . '/ims-stub-crm-' . getmypid() . '.log';
function makeTenant(string $suffix, string $tier, int $crm = 1): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, crm_enabled) VALUES (?,?,'pro','override',?,?)", ["__LOOKUP_TEST__ {$suffix}", "lk{$suffix}@bizlq.local", $tier, $crm]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeUser(int $t, string $name): int {
    Database::query("INSERT INTO users (tenant_id, role, username, email, email_verified, password_hash) VALUES (?, 'tenant_admin', ?, ?, 1, ?)", [$t, $name, "{$name}@lk.test", password_hash('pw-123456', PASSWORD_BCRYPT)]);
    return (int)Database::lastInsertId();
}
function makeProduct(int $t): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'LkCat ' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,'Lookup Item',5000,10000,'pieces',0)", [$t, $c]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,500)", [$t, $p]);
    return $p;
}
function useTenant(int $t, ?int $user = null): void { $_SESSION['tenant_id'] = $t; if ($user) $_SESSION['user_id'] = $user; Permission::flush(); Crm::flush(); }
register_shutdown_function(function () use (&$made, $stubLog) {
    foreach ($made as $id) {
        foreach (['integration_feed', 'customers', 'financial_ledger', 'sale_items', 'sales', 'stock_movements', 'opening_stock_records', 'closing_stock_records', 'business_days', 'inventory', 'products', 'categories', 'tenant_audit_log', 'users', 'role_permissions', 'roles', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    try { Database::query("DELETE FROM integration_state WHERE name = 'circuit:crm_lookup'"); Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'lookup:%' OR bucket LIKE 'login:%'"); } catch (Throwable $e) {}
    @unlink($stubLog);
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'lookup:%' OR bucket LIKE 'login:%'");
Database::query("DELETE FROM integration_state WHERE name = 'circuit:crm_lookup'");

$T = makeTenant('a', 'smb'); $uA = makeUser($T, 'lk_a');
$TE = makeTenant('ent', 'enterprise'); $uE = makeUser($TE, 'lk_e');
$TB = makeTenant('b', 'smb'); $uB = makeUser($TB, 'lk_b');
$TO = makeTenant('off', 'smb', 0); $uO = makeUser($TO, 'lk_off');
$today = date('Y-m-d');
$P = makeProduct($T); $PE = makeProduct($TE); $PB = makeProduct($TB);
foreach ([[$T, $uA], [$TE, $uE], [$TB, $uB]] as [$t, $u]) { useTenant($t, $u); BusinessDayModel::openDay(); }
$sell = function (int $t, int $u, int $p, string $phone, string $name = '') use ($today) {
    useTenant($t, $u);
    return SaleModel::create($today, [['product_id' => $p, 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_phone' => $phone, 'customer_name' => $name]);
};

echo "\n=== A: the local answer ===\n";
$sell($T, $uA, $P, '08031230001', 'Old Name'); $sell($T, $uA, $P, '08031230001', 'Newest Name'); $last = $sell($T, $uA, $P, '08031230001', '');
$r = LookupModel::local($T, '+2348031230001');
check('it counts completed purchases and reads Returning customer, N purchases', $r['purchase_count'] === 3 && $r['label'] === 'Returning customer, 3 purchases' && $r['found'] === true);
check('the name is the most recent non-empty one', $r['name'] === 'Newest Name');
useTenant($T, $uA); SaleModel::void((int)$last['sale_id']);
check('a voided sale no longer counts', LookupModel::local($T, '+2348031230001')['purchase_count'] === 2);
$sell($T, $uA, $P, '08031230002', 'One Timer');
check('one purchase reads "1 purchase" (singular)', LookupModel::local($T, '+2348031230002')['label'] === 'Returning customer, 1 purchase');
$r = LookupModel::local($T, '+2348039990000');
check('an unknown phone is a new customer', $r['found'] === false && $r['purchase_count'] === 0 && $r['name'] === null && $r['label'] === 'New customer');
$r = LookupModel::local($TB, '+2348031230001');
check('another business never sees this business customers (tenant isolation)', $r['found'] === false && $r['purchase_count'] === 0);
useTenant($TE, $uE);
[$ok, $cid] = CustomerModel::create(['name' => 'Acme Ltd', 'phone' => '0803 123 0009']);
$sell($TE, $uE, $PE, '08031230009', 'Walk-in typed name');
$r = LookupModel::local($TE, '+2348031230009');
check('for Enterprise the customer record is the authoritative name', $r['name'] === 'Acme Ltd' && $r['purchase_count'] === 1);
[$ok, $cid2] = CustomerModel::create(['name' => 'Rarely Bought', 'phone' => '0803 123 0010']);
$r = LookupModel::local($TE, '+2348031230010');
check('a customer with no purchases yet is known', $r['found'] === true && $r['purchase_count'] === 0 && $r['label'] === 'Known customer, no purchases yet');
check('the answer is in the contract shape: ISO time, enrich flag', LookupModel::local($T, '+2348031230001')['last_purchase_at'] !== null && preg_match('/[+-]\d{2}:\d{2}$/', LookupModel::local($T, '+2348031230001')['last_purchase_at']) === 1 && LookupModel::local($T, '+2348031230001')['enrich'] === true);
$t0 = microtime(true); for ($i = 0; $i < 50; $i++) LookupModel::local($T, '+2348031230001'); $ms = (microtime(true) - $t0) * 1000 / 50;
check('the local lookup is fast (under 50 ms each)', $ms < 50, sprintf('%.1f ms', $ms));

echo "\n=== B: the endpoint over real HTTP ===\n";
$stub = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . ($stubPort = random_int(41000, 45000)), __DIR__ . '/_stub_crm.php'], [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/ims-stubcrm.out', 'w'], 2 => ['file', sys_get_temp_dir() . '/ims-stubcrm.err', 'w']], $p1, null, array_merge(getenv(), ['STUB_LOG' => $stubLog]));
for ($i = 0, $up = false; $i < 50 && !$up; $i++) { $fp = @fsockopen('127.0.0.1', $stubPort, $e1, $e2, 0.2); if ($fp) { fclose($fp); $up = true; } else usleep(100000); }
check('the stub CRM started', $up);
[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '1', 'IMS_TEST_CRM_URL' => "http://127.0.0.1:{$stubPort}"]);
[$procOff, $portOff] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
check('the IMS test servers started', $port > 0 && $portOff > 0);

function get(int $port, string $path, string $jar): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 15, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $t0 = microtime(true); $b = curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return ['status' => $st, 'json' => json_decode((string)$b, true), 'ms' => (microtime(true) - $t0) * 1000];
}
function login(int $port, string $user, string $jar): void {
    $ch = curl_init("http://127.0.0.1:{$port}/login.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => 'pw-123456', 'csrf_token' => ims_login_token($port, $jar)]), CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    curl_exec($ch); curl_close($ch);
}
$jar = tempnam(sys_get_temp_dir(), 'lkjar'); $jarOff = tempnam(sys_get_temp_dir(), 'lkjar'); $jarAnon = tempnam(sys_get_temp_dir(), 'lkjar');
login($port, 'lk_a', $jar); login($portOff, 'lk_off', $jarOff);
$q = fn(string $phone, bool $enrich = false) => '/customer_lookup.php?phone=' . urlencode($phone) . ($enrich ? '&enrich=1' : '');

$r = get($port, $q('0803 123 0001'), $jar);
check('a signed-in user gets the local answer', $r['status'] === 200 && $r['json']['purchase_count'] === 2 && $r['json']['name'] === 'Newest Name' && !isset($r['json']['crm']), "status {$r['status']}");
$r = get($port, $q('12345'), $jar);
check('an invalid phone is valid:false, not an error', $r['status'] === 200 && $r['json']['valid'] === false);
check('not signed in: 401', get($port, $q('0803 123 0001'), $jarAnon)['status'] === 401);
check('with the integration off the endpoint is a plain 404', get($portOff, $q('0803 123 0001'), $jarOff)['status'] === 404);
$jarB = tempnam(sys_get_temp_dir(), 'lkjar'); login($port, 'lk_off', $jarB);
check('a business that is not switched on is a 404 too', get($port, $q('0803 123 0001'), $jarB)['status'] === 404);
$jarBB = tempnam(sys_get_temp_dir(), 'lkjar'); login($port, 'lk_b', $jarBB);
check('over HTTP another business does not see this one customer either', get($port, $q('0803 123 0001'), $jarBB)['json']['found'] === false);
$acRoles = RoleModel::ensureSystemRoles($T);
Database::query("INSERT INTO users (tenant_id, role, role_id, username, email, email_verified, password_hash) VALUES (?, 'member', ?, 'lk_acct', 'lk_acct@lk.test', 1, ?)", [$T, $acRoles['Accountant'], password_hash('pw-123456', PASSWORD_BCRYPT)]);
$jarAc = tempnam(sys_get_temp_dir(), 'lkjar'); login($port, 'lk_acct', $jarAc);
$ac = get($port, $q('0803 123 0001'), $jarAc);
check('an Accountant (no sales.record, no crm.view) is refused the lookup (F-045)', $ac['status'] === 403 && !isset($ac['json']['name']), "status {$ac['status']}");
Database::query("INSERT INTO rate_limits (bucket, attempts, window_start) VALUES (?, 120, NOW()) ON DUPLICATE KEY UPDATE attempts = 120, window_start = NOW()", ['lookup:' . $uB]);
check('the 121st lookup in a minute by one user is 429', get($port, $q('0803 123 0001'), $jarBB)['status'] === 429);

echo "\n=== C: CRM enrichment ===\n";
Schema::setDirectory(dirname(__DIR__, 2) . '/vendor/bizlq/core/contracts/v1');
$r = get($port, $q('0803 123 1111', true), $jar);
check('found in the CRM: the corrected name, tags and profile link come back', $r['status'] === 200 && ($r['json']['crm']['checked'] ?? false) === true && $r['json']['crm']['found'] === true
    && $r['json']['crm']['name'] === 'Chika Eze-Okafor' && $r['json']['crm']['tags'] === ['Wholesale', 'VIP'] && str_contains($r['json']['crm']['profile_url'], 'customer.php?id=123'), json_encode($r['json']['crm'] ?? null));
check('the stub saw a validly signed call carrying this business id and the normalised phone', file_exists($stubLog) && str_contains((string)file_get_contents($stubLog), "{$T} +2348031231111"));
$r = get($port, $q('0803 123 2222', true), $jar);
check('not in the CRM: checked, found false, the local answer stands', ($r['json']['crm']['checked'] ?? false) === true && $r['json']['crm']['found'] === false && isset($r['json']['label']));
$r = get($port, $q('0803 123 3333', true), $jar);
check('a slow CRM is cut off at about one second: unchecked, no error, local answer intact', $r['status'] === 200 && ($r['json']['crm']['checked'] ?? true) === false && $r['ms'] < 2200 && isset($r['json']['label']), sprintf('%.0f ms', $r['ms']));
$r = get($port, $q('0803 123 5555', true), $jar);
check('an answer that is not JSON is ignored (unchecked)', ($r['json']['crm']['checked'] ?? true) === false);
$r = get($port, $q('0803 123 6666', true), $jar);
check('an answer that breaks the contract is ignored (unchecked)', ($r['json']['crm']['checked'] ?? true) === false);
check('the non-enriched call never touches the CRM', (function () use ($port, $jar, $q, $stubLog) {
    $before = substr_count((string)file_get_contents($stubLog), "\n"); get($port, $q('0803 123 1111', false), $jar);
    return substr_count((string)file_get_contents($stubLog), "\n") === $before; })());

echo "\n=== D: the circuit breaker ===\n";
Database::query("DELETE FROM integration_state WHERE name = 'circuit:crm_lookup'");
$calls = fn() => substr_count((string)file_get_contents($stubLog), "\n");
$n0 = $calls();
for ($i = 0; $i < 3; $i++) get($port, $q('0803 123 4444', true), $jar);
check('three failures in a row reach the CRM three times', $calls() - $n0 === 3);
$r = get($port, $q('0803 123 1111', true), $jar);
check('then the breaker is open: the next lookups do not call the CRM at all and answer instantly', $calls() - $n0 === 3 && ($r['json']['crm']['checked'] ?? true) === false && $r['ms'] < 500, sprintf('%.0f ms', $r['ms']));
check('...the state is kept in the database (shared hosting has no cache)', preg_match('/^3:\d+$/', (string)Database::fetchValue("SELECT value FROM integration_state WHERE name = 'circuit:crm_lookup'")) === 1);
Database::query("UPDATE integration_state SET value = ? WHERE name = 'circuit:crm_lookup'", ['3:' . (time() - 1)]);
$r = get($port, $q('0803 123 1111', true), $jar);
check('after the 60 seconds the next lookup tries the CRM again, and a success closes the breaker', ($r['json']['crm']['checked'] ?? false) === true && $calls() - $n0 === 4
    && Database::fetchValue("SELECT value FROM integration_state WHERE name = 'circuit:crm_lookup'") === '0:0');
for ($i = 0; $i < 4; $i++) get($port, $q('0803 123 7777', true), $jar);
check('a refusal (403) is the CRM saying no, not a sick CRM: it never trips the breaker', $calls() - $n0 === 8 && Database::fetchValue("SELECT value FROM integration_state WHERE name = 'circuit:crm_lookup'") === '0:0');
Database::query("DELETE FROM integration_state WHERE name = 'circuit:crm_lookup'");

echo "\n=== E: a sale is never affected ===\n";
stopTestServer($stub);
Database::query("DELETE FROM integration_state WHERE name = 'circuit:crm_lookup'");
$r = get($port, $q('0803 123 1111', true), $jar);
check('with the CRM completely down the lookup still answers locally, unchecked', $r['status'] === 200 && ($r['json']['crm']['checked'] ?? true) === false && isset($r['json']['label']), sprintf('%.0f ms', $r['ms']));
useTenant($T, $uA);
$t0 = microtime(true);
$s = SaleModel::create($today, [['product_id' => $P, 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_phone' => '08031231111', 'customer_name' => 'While CRM Down']);
check('a sale made while the CRM is down is recorded, quickly, with its pointer', $s['success'] === true && (microtime(true) - $t0) < 2
    && (int)Database::fetchValue("SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ? AND entity_id = ?", [$T, (int)$s['sale_id']]) === 1);

stopTestServer($proc); stopTestServer($procOff);
$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
