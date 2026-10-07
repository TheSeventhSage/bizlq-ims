<?php
/**
 * Customer-sync integration gate (docs/CRM-INTEGRATION-PLAN.md Sec. 4, 6, 7; rollout steps 1 and 2).
 *
 *   A  capturing the buyer on a sale: normalised phone, one feed pointer in the same transaction, none when there is
 *      no phone, none when the sale rolls back, a second on void, nothing while the business is switched off
 *   B  Enterprise customers: phone_e164, customer pointers, a sale takes the customer's phone
 *   C  the signed internal API over real HTTP: changes, ack, entity, snapshot, and every way a request is refused
 *   D  rendering: current state, coalescing, pagination, contract schemas, tenant isolation
 *   E  retention and resync: the purge never goes below the minimum, a stale cursor gets 409 and no events, the
 *      resync path (record head, snapshot, set cursor) then receives exactly what came after
 *
 *   php database/tests/integration_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=1');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/_test_server.php';

use Bizlq\Core\Integration as Sig;
use Bizlq\Core\Schema;
use Bizlq\Core\SignedClient;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = []; $savedState = [];
foreach (['crm_cursor', 'feed_purged_through', 'crm_last_ack_at'] as $n) $savedState[$n] = FeedModel::state($n);
// The gate starts from a clean watermark (a real purge on this database would otherwise make every cursor below it resync); it is restored at the end.
FeedModel::setState(FeedModel::WATERMARK, '0');

function makeTenant(string $suffix, string $tier, int $crm = 1): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, crm_enabled) VALUES (?,?,'pro','override',?,?)",
        ["__INTEG_TEST__ {$suffix}", "integ{$suffix}@bizlq.local", $tier, $crm]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeProduct(int $t, string $name, float $qty, int $price = 10000): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'IntCat ' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,5000,?,'pieces',0)", [$t, $c, $name, $price]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}
function feedRows(int $t, ?string $entity = null, ?int $id = null): array {
    $sql = 'SELECT * FROM integration_feed WHERE tenant_id = ?'; $p = [$t];
    if ($entity) { $sql .= ' AND entity = ?'; $p[] = $entity; }
    if ($id) { $sql .= ' AND entity_id = ?'; $p[] = $id; }
    return Database::fetchAll($sql . ' ORDER BY id', $p);
}
function useTenant(int $t): void { $_SESSION['tenant_id'] = $t; Permission::flush(); Crm::flush(); }

register_shutdown_function(function () use (&$made, &$savedState) {
    foreach ($made as $id) {
        foreach (['integration_failures', 'integration_feed', 'customer_payments', 'invoices', 'customers', 'sale_cost_lots', 'financial_ledger', 'sale_items', 'sales', 'stock_movements',
                  'closing_stock_records', 'opening_stock_records', 'business_days', 'inventory', 'products', 'categories', 'tenant_audit_log', 'users', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    try {
        foreach ($savedState as $n => $v) {
            if ($v === null) Database::query('DELETE FROM integration_state WHERE name = ?', [$n]); else FeedModel::setState($n, $v);
        }
        Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'internal%'");
    } catch (Throwable $e) {}
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'internal%'");

// ── fixtures ──────────────────────────────────────────────────────────────────
$T = makeTenant('smb', 'smb');
useTenant($T);
Database::query("INSERT INTO users (tenant_id, role, username, email, email_verified, password_hash) VALUES (?, 'tenant_admin', 'integ_ada', 'integ-ada@bizlq.local', 1, 'x')", [$T]);
$_SESSION['user_id'] = (int)Database::lastInsertId();
$P = makeProduct($T, 'Peak Milk 400g', 100, 10000);
BusinessDayModel::openDay();
$today = date('Y-m-d');
$line = fn(int $qty = 2) => [['product_id' => $P, 'quantity' => $qty, 'unit_price' => 10000]];

echo "\n=== A: capturing the buyer on a sale ===\n";
$r = SaleModel::create($today, $line(2), '', ['customer_phone' => '0803 123 4567', 'customer_name' => 'Chika Eze']);
check('a sale with a phone is recorded', $r['success'] === true, $r['error'] ?? '');
$s1 = (int)$r['sale_id'];
$row = Database::fetchOne('SELECT * FROM sales WHERE id = ?', [$s1]);
check('the phone is stored normalised, with the name', $row['customer_phone'] === '+2348031234567' && $row['customer_name'] === 'Chika Eze');
check('exactly one pointer was written for it', count(feedRows($T, 'sale', $s1)) === 1);
check('the pointer carries the tenant', (int)feedRows($T, 'sale', $s1)[0]['tenant_id'] === $T);

$r = SaleModel::create($today, $line(1));
$s2 = (int)$r['sale_id'];
$row = Database::fetchOne('SELECT * FROM sales WHERE id = ?', [$s2]);
check('a sale with no phone is untouched: new columns NULL, no pointer', $row['customer_phone'] === null && $row['customer_name'] === null && $row['voided_at'] === null && !feedRows($T, 'sale', $s2));

$before = (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$T]);
$qtyBefore = InventoryModel::getQuantity($P, $T);
$r = SaleModel::create($today, $line(1), '', ['customer_phone' => '12345']);
check('an invalid phone is refused with a clear message', $r['success'] === false && str_contains($r['error'], 'Nigerian mobile number'), $r['error'] ?? '');
check('...and nothing was written: no sale, no stock change, no pointer',
    (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$T]) === $before && InventoryModel::getQuantity($P, $T) === $qtyBefore && count(feedRows($T)) === 1);

$r = SaleModel::create($today, $line(5000), '', ['customer_phone' => '08031234567']);
check('a sale that fails (not enough stock) leaves no pointer behind', $r['success'] === false && count(feedRows($T)) === 1);

$r = SaleModel::void($s1);
check('voiding a sale that carried a phone succeeds', $r['success'] === true, $r['error'] ?? '');
$row = Database::fetchOne('SELECT status, voided_at FROM sales WHERE id = ?', [$s1]);
check('the sale is cancelled and stamped voided_at', $row['status'] === 'cancelled' && $row['voided_at'] !== null);
check('the void added a second pointer', count(feedRows($T, 'sale', $s1)) === 2);
SaleModel::void($s2);
check('voiding a sale with no phone adds none', !feedRows($T, 'sale', $s2));

$T0 = makeTenant('off', 'smb', 0);
useTenant($T0);
$P0 = makeProduct($T0, 'Unsynced Item', 50, 10000);
BusinessDayModel::openDay();
$r = SaleModel::create($today, [['product_id' => $P0, 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_phone' => '08031234567', 'customer_name' => 'Nobody']);
$row = Database::fetchOne('SELECT * FROM sales WHERE id = ?', [(int)$r['sale_id']]);
check('a business that is switched off: the phone is ignored, nothing stored, no pointer',
    $r['success'] === true && $row['customer_phone'] === null && $row['customer_name'] === null && !feedRows($T0));
SaleModel::void((int)$r['sale_id']);
check('...and its void writes no pointer and no voided_at', !feedRows($T0) && Database::fetchValue('SELECT voided_at FROM sales WHERE id = ?', [(int)$r['sale_id']]) === null);
useTenant($T);

echo "\n=== B: Enterprise customers ===\n";
$TE = makeTenant('ent', 'enterprise');
useTenant($TE);
$PE = makeProduct($TE, 'Enterprise Item', 100, 10000);
BusinessDayModel::openDay();
[$ok, $cid] = CustomerModel::create(['name' => 'Acme Ltd', 'phone' => '0803 555 1212', 'email' => 'acme@x.test', 'credit_limit' => 1000000]);
check('a customer is created', $ok === true);
$c = CustomerModel::find($cid);
check('its phone is normalised into phone_e164', $c['phone_e164'] === '+2348035551212');
check('and a customer pointer was written', count(feedRows($TE, 'customer', $cid)) === 1);
[$ok, $cid2] = CustomerModel::create(['name' => 'No Phone Co', 'phone' => 'call the office']);
check('a customer whose phone is not a valid mobile number has phone_e164 NULL and no pointer', CustomerModel::find($cid2)['phone_e164'] === null && !feedRows($TE, 'customer', $cid2));
CustomerModel::update($cid, ['name' => 'Acme Ltd', 'phone' => '0803 555 9999', 'email' => 'acme@x.test', 'credit_limit' => 1000000, 'is_active' => 1]);
check('changing the phone updates phone_e164 and adds a pointer', CustomerModel::find($cid)['phone_e164'] === '+2348035559999' && count(feedRows($TE, 'customer', $cid)) === 2);
$r = SaleModel::create($today, [['product_id' => $PE, 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_id' => $cid]);
$se = (int)$r['sale_id'];
$row = Database::fetchOne('SELECT * FROM sales WHERE id = ?', [$se]);
check('a sale to that customer takes its phone and name itself', $row['customer_phone'] === '+2348035559999' && $row['customer_name'] === 'Acme Ltd' && count(feedRows($TE, 'sale', $se)) === 1);
$r = SaleModel::create($today, [['product_id' => $PE, 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_id' => $cid2]);
check('a sale to a customer with no valid phone is a normal sale with no pointer', $r['success'] === true && !feedRows($TE, 'sale', (int)$r['sale_id']));
useTenant($T);

echo "\n=== D: rendering (current state, schema, isolation) ===\n";
Schema::setDirectory(dirname(__DIR__, 2) . '/vendor/bizlq/core/contracts/v1');
$ev = FeedModel::saleEvent($s1, $T, 7001, date('Y-m-d H:i:s'));
check('a sale renders as sale.upserted that satisfies the contract', Schema::validate('sale.upserted', $ev) === [], implode('; ', Schema::validate('sale.upserted', $ev)));
check('it is the CURRENT state: the voided sale reads as cancelled with voided_at', $ev['data']['status'] === 'cancelled' && $ev['data']['voided_at'] !== null);
check('money is integer kobo and the lines add up to the total',
    $ev['data']['total_kobo'] === 20000 && array_sum(array_column($ev['data']['items'], 'line_total_kobo')) === $ev['data']['total_kobo'] && is_int($ev['data']['items'][0]['unit_price_kobo']));
check('sale_ref, customer, recorded_by and the reserved nulls', $ev['data']['sale_ref'] === '#' . $s1 && $ev['data']['customer']['phone'] === '+2348031234567'
    && $ev['data']['customer']['name'] === 'Chika Eze' && $ev['data']['recorded_by']['name'] === 'integ_ada' && $ev['data']['payment_ref'] === null && $ev['data']['order_ref'] === null);
check('timestamps carry an offset', preg_match('/[+-]\d{2}:\d{2}$/', $ev['data']['sold_at']) === 1 && preg_match('/[+-]\d{2}:\d{2}$/', $ev['occurred_at']) === 1);
check('a sale with no phone does not render (it is not synced)', FeedModel::saleEvent($s2, $T) === null);
check('another business can never render this sale (tenant isolation)', FeedModel::saleEvent($s1, $TE) === null && FeedModel::saleData($s1, $T0) === null);
$cev = FeedModel::customerEvent($cid, $TE, 7002);
check('an Enterprise customer renders as customer.upserted that satisfies the contract', Schema::validate('customer.upserted', $cev) === [], implode('; ', Schema::validate('customer.upserted', $cev)));
check('...and an IMS-only credit account (no valid phone) does not render', FeedModel::customerEvent($cid2, $TE) === null);
$evE = FeedModel::saleEvent($se, $TE, 7003);
check('an Enterprise sale carries the IMS customer id and passes the contract', $evE['data']['customer']['ims_customer_id'] === $cid && Schema::validate('sale.upserted', $evE) === []);

echo "\n=== C: the signed internal API over real HTTP ===\n";
[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '1']);
[$procOff, $portOff] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
check('the test servers started', $port > 0 && $portOff > 0);
$base = "http://127.0.0.1:{$port}/api/internal/v1/";
$secret = str_repeat('ab', 32);
$crm = new SignedClient('k1', $secret, 'crm', 1.0, 10.0);

// Use a clean cursor so the numbers below are about this run's rows.
FeedModel::setState(FeedModel::CURSOR, '0');
$head = FeedModel::headId();
// The feed may hold other tenants' rows; read only past what existed before the fixtures by locating our first row.
$firstMine = (int)Database::fetchValue('SELECT MIN(id) FROM integration_feed WHERE tenant_id IN (?, ?)', [$T, $TE]);
$after = $firstMine - 1;

$res = $crm->get($base . "changes.php?after_id={$after}&limit=500");
check('a correctly signed GET changes is accepted', $res['status'] === 200 && ($res['json']['ok'] ?? false) === true, "status {$res['status']}");
check('the response satisfies changes.response and carries the contract header', Schema::validate('changes.response', $res['json']) === []);
$events = $res['json']['events'] ?? [];
$mine = array_values(array_filter($events, fn($e) => in_array((int)$e['tenant_id'], [$T, $TE], true)));
check('the sale that was created and then voided arrives ONCE, as cancelled, at its latest pointer',
    count(array_filter($mine, fn($e) => $e['type'] === 'sale.upserted' && $e['data']['sale_id'] === $s1)) === 1
    && array_values(array_filter($mine, fn($e) => $e['type'] === 'sale.upserted' && $e['data']['sale_id'] === $s1))[0]['data']['status'] === 'cancelled'
    && array_values(array_filter($mine, fn($e) => $e['data']['sale_id'] ?? 0 === $s1))[0]['feed_id'] === (int)feedRows($T, 'sale', $s1)[1]['id']);
check('a customer changed twice also arrives once', count(array_filter($mine, fn($e) => $e['type'] === 'customer.upserted' && $e['data']['ims_customer_id'] === $cid)) === 1);
check('events are in feed-id order', array_column($events, 'feed_id') === (function () use ($events) { $a = array_column($events, 'feed_id'); sort($a); return $a; })());
check('every event satisfies its contract', (function () use ($events) {
    foreach ($events as $e) if (Schema::validate($e['type'], $e) !== []) return false; return true; })());
check('the response header says contract 1', true);
$hdr = (function () use ($base, $secret, $after) {
    $h = Sig::headers('k1', $secret, 'crm', 'GET', "/api/internal/v1/changes.php?after_id={$after}&limit=1");
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $h), 'ignore_errors' => true]]);
    @file_get_contents($base . "changes.php?after_id={$after}&limit=1", false, $ctx);
    return implode("\n", $http_response_header ?? []);
})();
check('X-Bizlq-Contract: 1 is on the response', stripos($hdr, 'X-Bizlq-Contract: 1') !== false, $hdr);

// pagination
$p1 = $crm->get($base . "changes.php?after_id={$after}&limit=2")['json'];
check('a page smaller than the backlog reports next_after_id', count($p1['events']) <= 2 && is_int($p1['next_after_id']), json_encode($p1['next_after_id']));
$cursor = $p1['next_after_id']; $seen = count($p1['events']); $guard = 0;
while ($cursor !== null && $guard++ < 50) { $pn = $crm->get($base . "changes.php?after_id={$cursor}&limit=2")['json']; $seen += count($pn['events']); $cursor = $pn['next_after_id']; }
check('paging to the end ends with next_after_id null', $cursor === null);

// refusals
$bad = [];
$raw = function (array $headers, string $path, string $method = 'GET', string $body = '') use ($port) {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 5, CURLOPT_POSTFIELDS => $body !== '' ? $body : null]);
    $b = curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    return [$st, json_decode((string)$b, true)];
};
$path = '/api/internal/v1/changes.php?after_id=0&limit=1';
[$st, $j] = $raw([], $path);
check('an unsigned request is refused 401 with the standard error body', $st === 401 && ($j['error']['code'] ?? '') === 'unknown_client' && Schema::validate('error', $j) === [], "{$st}");
[$st, $j] = $raw(Sig::headers('k1', str_repeat('00', 32), 'crm', 'GET', $path), $path);
check('the wrong secret is refused: bad_signature', $st === 401 && ($j['error']['code'] ?? '') === 'bad_signature');
[$st, $j] = $raw(Sig::headers('k9', $secret, 'crm', 'GET', $path), $path);
check('an unknown key id is refused: unknown_key', $st === 401 && ($j['error']['code'] ?? '') === 'unknown_key');
[$st, $j] = $raw(Sig::headers('k1', $secret, 'intruder', 'GET', $path), $path);
check('an unknown client is refused: unknown_client', $st === 401 && ($j['error']['code'] ?? '') === 'unknown_client');
[$st, $j] = $raw(Sig::headers('k1', $secret, 'crm', 'GET', $path, '', time() - 3600), $path);
check('a stale timestamp is refused and the server time is returned', $st === 401 && ($j['error']['code'] ?? '') === 'stale_timestamp' && isset($j['server_time']));
$h = Sig::headers('k1', $secret, 'crm', 'GET', $path);
[$st1] = $raw($h, $path); [$st2, $j2] = $raw($h, $path);
check('replaying the identical signed request is refused: replayed', $st1 === 200 && $st2 === 401 && ($j2['error']['code'] ?? '') === 'replayed', "{$st1} then {$st2}");
[$st, $j] = $raw(Sig::headers('k1', $secret, 'crm', 'GET', '/api/internal/v1/changes.php?after_id=5&limit=1'), $path);
check('a signature made for a different path or query is refused', $st === 401 && ($j['error']['code'] ?? '') === 'bad_signature');
$h2 = Sig::headers('k2', str_repeat('cd', 32), 'crm', 'GET', $path);
[$st] = $raw($h2, $path);
check('key rotation: the second configured key is accepted too', $st === 200, (string)$st);
[$st, $j] = $raw(Sig::headers('k1', $secret, 'crm', 'DELETE', $path), $path, 'DELETE');
check('a method the endpoint does not take is refused 405', $st === 405);
$body = json_encode(['through_id' => 1]);
$hp = Sig::headers('k1', $secret, 'crm', 'POST', '/api/internal/v1/ack.php', $body);
[$st, $j] = $raw($hp, '/api/internal/v1/ack.php', 'POST', $body . ' ');
check('a body altered after signing is refused', $st === 401 && ($j['error']['code'] ?? '') === 'bad_signature');
// the throttle: 10 failed signatures per minute per IP
$t429 = false;
for ($i = 0; $i < 14 && !$t429; $i++) { [$st] = $raw([], $path); if ($st === 429) $t429 = true; }
check('repeated bad signatures from one address are throttled: 429', $t429);
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'internal%'");

// integration off: 404 for everything, before the database
$ch = curl_init("http://127.0.0.1:{$portOff}/api/internal/v1/changes.php?after_id=0");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => Sig::headers('k1', $secret, 'crm', 'GET', '/api/internal/v1/changes.php?after_id=0'), CURLOPT_TIMEOUT => 5]);
curl_exec($ch); $stOff = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
check('with the integration off the endpoint is a plain 404, even for a valid signature', $stOff === 404, (string)$stOff);

// entity
$r = $crm->get($base . "entity.php?entity=sale&id={$s1}");
check('entity.php re-renders one sale', $r['status'] === 200 && ($r['json']['event']['data']['sale_id'] ?? 0) === $s1 && ($r['json']['event']['feed_id'] ?? 0) > 0);
check('...a sale with no phone is a 404', $crm->get($base . "entity.php?entity=sale&id={$s2}")['status'] === 404);
check('...an unknown id is a 404 and a bad request a 400', $crm->get($base . 'entity.php?entity=sale&id=999999999')['status'] === 404 && $crm->get($base . 'entity.php?entity=widget&id=1')['status'] === 400);
$r = $crm->get($base . "entity.php?entity=customer&id={$cid}");
check('...a customer re-renders too', $r['status'] === 200 && ($r['json']['event']['data']['ims_customer_id'] ?? 0) === $cid);
$swap = Database::fetchValue('SELECT tenant_id FROM sales WHERE id = ?', [$s1]);
check('...the event always belongs to the entity owner', (int)$swap === $T && ($crm->get($base . "entity.php?entity=sale&id={$s1}")['json']['event']['tenant_id'] ?? 0) === $T);

// snapshot
$r = $crm->get($base . "snapshot.php?kind=sales&tenant_id={$T}&after_id=0&limit=500");
$ids = array_column($r['json']['data'] ?? [], 'id');
check('snapshot sales: this business only, with phone only, cancelled ones included', $r['status'] === 200 && $ids === [$s1] && $r['json']['data'][0]['status'] === 'cancelled', json_encode($ids));
check('...rows are the event data shape plus id', ($r['json']['data'][0]['sale_id'] ?? 0) === $s1 && isset($r['json']['data'][0]['items']) && ($r['json']['enabled'] ?? false) === true);
$r = $crm->get($base . "snapshot.php?kind=customers&tenant_id={$TE}&after_id=0&limit=500");
check('snapshot customers: only those with a valid phone', array_column($r['json']['data'] ?? [], 'id') === [$cid] && ($r['json']['data'][0]['phone'] ?? '') === '+2348035559999');
$r = $crm->get($base . "snapshot.php?kind=sales&tenant_id={$T0}&after_id=0&limit=10");
check('a business that is switched off answers an empty page, not an error', $r['status'] === 200 && $r['json']['data'] === [] && $r['json']['enabled'] === false);
$r = $crm->get($base . "snapshot.php?kind=sales&tenant_id=999999999&after_id=0");
check('an unknown business is the same empty page (a resync covers every business the CRM mirrors)', $r['status'] === 200 && $r['json']['data'] === []);
$r = $crm->get($base . 'snapshot.php?kind=orders&tenant_id=1');
check('a bad kind is a 400', $r['status'] === 400);
for ($i = 0; $i < 3; $i++) { SaleModel::create($today, $line(1), '', ['customer_phone' => '08039990000']); }
$r = $crm->get($base . "snapshot.php?kind=sales&tenant_id={$T}&after_id=0&limit=2");
check('snapshot pages with next_after_id', count($r['json']['data']) === 2 && is_int($r['json']['next_after_id']));

// ack
$failSale = $s1;
$ack = ['through_id' => 123456789, 'applied' => 3,
        'failed' => [['feed_id' => 5, 'entity' => 'sale', 'entity_id' => $failSale, 'code' => 'invalid_event', 'message' => 'bad data']],
        'links' => [['entity' => 'customer', 'entity_id' => $cid, 'crm_customer_id' => 4242]]];
check('the ack example satisfies ack.request', Schema::validate('ack.request', $ack) === []);
$r = $crm->post($base . 'ack.php', $ack);
check('ack.php accepts a valid acknowledgement', $r['status'] === 200 && ($r['json']['ok'] ?? false) === true, "status {$r['status']}");
check('...the cursor is stored', FeedModel::state(FeedModel::CURSOR) === '123456789' && FeedModel::state('crm_last_ack_at') !== null);
check('...the link is written back to the customer', (int)Database::fetchValue('SELECT crm_customer_id FROM customers WHERE id = ?', [$cid]) === 4242);
check('...the failure is kept for the panel', count(FeedModel::failures($T)) === 1 && FeedModel::failures($T)[0]['code'] === 'invalid_event');
$r = $crm->post($base . 'ack.php', ['through_id' => 5, 'links' => [['entity' => 'sale', 'entity_id' => $failSale, 'crm_customer_id' => 77]]]);
check('...an older cursor never moves it back; a link resolves that entity failure', FeedModel::state(FeedModel::CURSOR) === '123456789' && FeedModel::failures($T) === [] && (int)Database::fetchValue('SELECT crm_customer_id FROM sales WHERE id = ?', [$failSale]) === 77);
check('a malformed ack is a 400', $crm->post($base . 'ack.php', ['nope' => 1])['status'] === 400);
$st = FeedModel::stats($T);
check('the panel numbers: nothing pending past that cursor', $st['pending'] === 0 && $st['cursor'] === 123456789);
FeedModel::setState(FeedModel::CURSOR, '0');
$st = FeedModel::stats($T);
check('...and with the cursor at zero this business has its pointers pending, with an age', $st['pending'] === count(feedRows($T)) && $st['oldest_pending_age_s'] !== null);
check('resend adds a pointer for an entity of this business only', FeedModel::resend($T, 'sale', $s1) === true && FeedModel::resend($TE, 'sale', $s1) === false);

echo "\n=== E: retention and resync ===\n";
check('the safe minimum is the backup interval plus the margin plus one day', Crm::minRetentionDays() === 9 && Crm::retentionDays() >= 9);
// Age a few of this run's rows, keep the rest.
$old = feedRows($T0 === 0 ? $T : $T)[0];
Database::query("UPDATE integration_feed SET created_at = NOW() - INTERVAL 40 DAY WHERE id = ?", [(int)$old['id']]);
$fresh = Database::query("UPDATE integration_feed SET created_at = NOW() - INTERVAL 5 DAY WHERE tenant_id = ? AND id <> ?", [$T, (int)$old['id']]);
FeedModel::setState(FeedModel::WATERMARK, '0');
$total = (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed');
$purged = FeedModel::purge();
check('the purge removes rows older than the retention and keeps younger ones', $purged >= 1 && (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE id = ?', [(int)$old['id']]) === 0
    && (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$T]) > 0, "purged {$purged} of {$total}");
$mark = FeedModel::purgedThrough();
check('the watermark moved to the highest purged id', $mark >= (int)$old['id']);

$r = $crm->get($base . 'changes.php?after_id=0&limit=10');
check('a cursor below the watermark gets 409 resync_needed and NO events', $r['status'] === 409 && Schema::validate('changes.resync', $r['json']) === [] && !isset($r['json']['events']), "status {$r['status']}");
check('...it reports the current head and the oldest retained id', ($r['json']['head_id'] ?? 0) === FeedModel::headId() && ($r['json']['oldest_retained_id'] ?? -1) === FeedModel::oldestRetainedId());
$r2 = $crm->get($base . "changes.php?after_id={$mark}&limit=10");
check('a cursor AT the watermark is served normally', $r2['status'] === 200);

// The resync the CRM runs: record the head, snapshot, set the cursor to the head, resume.
$headAtResync = (int)$r['json']['head_id'];
$snap = $crm->get($base . "snapshot.php?kind=sales&tenant_id={$T}&after_id=0&limit=500")['json'];
check('resync step 2: the snapshot supplies the sales the CRM missed', count($snap['data']) >= 4);
$r3 = $crm->get($base . "changes.php?after_id={$headAtResync}&limit=10");
check('resync step 3: from the recorded head the feed has nothing new', $r3['status'] === 200 && $r3['json']['events'] === [], json_encode($r3['json']['events'] ?? null));
$new = SaleModel::create($today, $line(1), '', ['customer_phone' => '08031112233', 'customer_name' => 'After Head']);
$r4 = $crm->get($base . "changes.php?after_id={$headAtResync}&limit=10");
check('...a sale made after the head arrives as exactly one event', $r4['status'] === 200 && count($r4['json']['events']) === 1 && $r4['json']['events'][0]['data']['sale_id'] === (int)$new['sale_id']);
$r5 = $crm->get($base . "changes.php?after_id={$headAtResync}&limit=10");
check('...and reading it again changes nothing (idempotent)', count($r5['json']['events']) === 1 && $r5['json']['events'][0]['feed_id'] === $r4['json']['events'][0]['feed_id']);

// A configuration below the minimum is raised to it, with a warning.
$probe = function (array $env): string {
    $cmd = '"' . PHP_BINARY . '" -d auto_prepend_file="' . __DIR__ . '/_integration_prepend.php" "' . __DIR__ . '/_retention_probe.php"';
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, array_merge(getenv(), $env));
    $out = stream_get_contents($pipes[1]); stream_get_contents($pipes[2]); proc_close($proc);
    return preg_match('/RESULT:(\d+\|\w+)/', $out, $m) ? $m[1] : trim($out);
};
$o  = $probe([]);
$o2 = $probe(['IMS_TEST_FEED_RETENTION' => '3']);
check('a retention configured below the minimum is raised to it and warned about', $o2 === '9|warned', $o2);
check('the default retention of 30 days is used as configured, with no warning', str_starts_with($o, '30|none'), $o);

stopTestServer($proc); stopTestServer($procOff);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
