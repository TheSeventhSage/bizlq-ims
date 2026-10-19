<?php
// Gate: the IMS side of the Customers app contract (epoch, tenant-checked acks, erasure) and API scopes.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=1');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/_test_bootstrap.php';

use Bizlq\Core\Schema;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = []; $savedEpoch = FeedModel::state('feed_epoch');
function tenant(string $s): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, crm_enabled) VALUES (?,?,'pro','override','enterprise',1)", ["__CRMSIDE__ {$s}", "crmside{$s}@bizlq.local"]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
register_shutdown_function(function () use (&$made, $savedEpoch) {
    foreach ($made as $id) foreach (['api_tokens', 'integration_feed', 'invoices', 'customers', 'sale_items', 'sales', 'tenant_audit_log', 'tenants'] as $t) {
        try { Database::query("DELETE FROM `{$t}` WHERE " . ($t === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$id]); } catch (Throwable) {}
    }
    try { if ($savedEpoch === null) Database::query("DELETE FROM integration_state WHERE name = 'feed_epoch'"); else FeedModel::setState('feed_epoch', $savedEpoch); } catch (Throwable) {}
});
$A = tenant('a'); $B = tenant('b');
$_SESSION['tenant_id'] = $A; Crm::flush();

echo "\n=== X1: feed epoch (CRM-006) ===\n";
$e1 = FeedModel::epoch();
check('the epoch is stable until the feed is reset', $e1 === FeedModel::epoch() && preg_match('/^[0-9a-f]{16}$/', $e1) === 1);
check('a reset gives a new epoch', FeedModel::rotateEpoch() !== $e1);
$resp = ['ok' => true, 'epoch' => FeedModel::epoch(), 'head_id' => 1, 'next_after_id' => null, 'events' => []];
check('the changes answer with an epoch still satisfies the contract', Schema::validate('changes.response', $resp) === []);

echo "\n=== X2: acks name their business (CRM-007) ===\n";
Database::query("INSERT INTO customers (tenant_id, name, phone, phone_e164) VALUES (?, 'Ada', '08031230001', '+2348031230001')", [$A]);
$ca = (int)Database::lastInsertId();
Database::query("INSERT INTO customers (tenant_id, name, phone, phone_e164) VALUES (?, 'Bayo', '08031230002', '+2348031230002')", [$B]);
$cb = (int)Database::lastInsertId();
FeedModel::acknowledge(['through_id' => 0, 'links' => [['entity' => 'customer', 'entity_id' => $ca, 'crm_customer_id' => 11, 'tenant_id' => $B], ['entity' => 'customer', 'entity_id' => $cb, 'crm_customer_id' => 22, 'tenant_id' => $B]]]);
check('a link naming the wrong business is ignored; the right one is applied', Database::fetchValue('SELECT crm_customer_id FROM customers WHERE id = ?', [$ca]) === null && (int)Database::fetchValue('SELECT crm_customer_id FROM customers WHERE id = ?', [$cb]) === 22);

echo "\n=== X3: customer erasure (CRM-002) ===\n";
Database::query("INSERT INTO sales (tenant_id, sale_date, revenue, gross_total, cogs, gross_profit, status, customer_id, customer_phone, customer_name) VALUES (?, CURDATE(), 100, 100, 0, 100, 'completed', ?, '+2348031230001', 'Ada')", [$A, $ca]);
$sid = (int)Database::lastInsertId();
$before = (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$A]);
[$ok, $why] = CustomerModel::erase($ca, $A);
$c = Database::fetchOne('SELECT name, phone, phone_e164, email, address, is_active, erased_at FROM customers WHERE id = ?', [$ca]);
check('personal data is removed and the customer is switched off', $ok && $c['name'] === 'Erased customer' && $c['phone'] === null && $c['phone_e164'] === null && $c['erased_at'] !== null && (int)$c['is_active'] === 0, (string)$why);
$s = Database::fetchOne('SELECT customer_phone, customer_name FROM sales WHERE id = ?', [$sid]);
check('the phone and name on their sales are removed too; the sale stays', $s === ['customer_phone' => null, 'customer_name' => null] && (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE id = ?', [$sid]) === 1);
check('the feed gets a pointer for the customer and for each sale', (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$A]) === $before + 2);
$ev = FeedModel::customerEvent($ca, $A, 5);
check('the event says erased, with a null phone, and satisfies the contract', $ev !== null && $ev['data']['erased'] === true && $ev['data']['phone'] === null && Schema::validate('customer.upserted', $ev) === [], json_encode(Schema::validate('customer.upserted', $ev ?? [])));
check('erasing twice is refused', !CustomerModel::erase($ca, $A)[0]);
check('another business cannot erase this customer', !CustomerModel::erase($cb, $A)[0] && Database::fetchValue('SELECT name FROM customers WHERE id = ?', [$cb]) === 'Bayo');

echo "\n=== X4: API scopes per resource (F-046) ===\n";
$_SESSION['tenant_id'] = $A;
[$sec] = ApiTokenModel::create('only products', 'read:products,read:nonsense,write;drop', $A);
$tok = ApiTokenModel::resolve($sec);
check('unknown scopes are dropped when a token is made', $tok !== null && $tok['scopes'] === 'read:products', (string)($tok['scopes'] ?? ''));
check('a limited token reads its resource only', ApiTokenModel::hasScope($tok, 'read:products') && !ApiTokenModel::hasScope($tok, 'read:sales') && !ApiTokenModel::hasScope($tok, 'read:inventory'));
[$sec2] = ApiTokenModel::create('everything', 'read', $A);
$all = ApiTokenModel::resolve($sec2);
check('a plain read token reads every resource', ApiTokenModel::hasScope($all, 'read:sales') && ApiTokenModel::hasScope($all, 'read:products') && !ApiTokenModel::hasScope($all, 'write'));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
