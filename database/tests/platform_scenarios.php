<?php
/**
 * Phase 9 platform scenario tests (FR-ANALYTICS, FR-AUDIT, FR-NOTIF, FR-API).
 *
 * Verifies: audit logging captures privileged actions with before→after and no-ops for SMB;
 * reorder suggestions fire on low stock/velocity and auto-draft groups by supplier; the job queue
 * claims/runs/retries; notification digests enqueue once/day (throttled); API tokens hash at rest,
 * resolve, scope, and revoke; and none of it touches an SMB tenant (INV-1).
 *
 *   php database/tests/platform_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $tier): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,'pro','override',?)",
        ["__PLAT_TEST__ {$suffix}", "plat{$suffix}@bizlq.local", $tier]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeProduct(int $t, string $name, float $qty, float $reorder, float $price = 100, float $cost = 60): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, "PlatCat " . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',?)", [$t, $c, $name, $cost, $price, $reorder]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['expenses','customers','api_tokens','notification_prefs','jobs','tenant_audit_log','cash_up_approvals','cash_ups',
                  'grn_lines','goods_receipts','po_lines','purchase_orders','suppliers','cost_lots',
                  'financial_ledger','sale_items','sales','stock_movements','business_days',
                  'inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    // stray jobs with null tenant from tests
    try { Database::query("DELETE FROM jobs WHERE type='__test__'"); } catch (Throwable $e) {}
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

$T = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $T;
$_SESSION['user_id'] = 999; $_SESSION['username'] = 'tester';

echo "\n=== A: audit log records a privileged action with before→after ===\n";
AuditModel::log('test.action', 'thing', 7, ['x' => 1], ['x' => 2]);
$log = AuditModel::all([], 1, $T)['data'];
check('one audit row written', count($log) === 1);
check('captures actor + action', $log[0]['actor_name'] === 'tester' && $log[0]['action'] === 'test.action');
check('before/after JSON stored', $log[0]['before_json'] === '{"x":1}' && $log[0]['after_json'] === '{"x":2}');

echo "\n=== A2: edits, deletes and voids are audited with before/after, and can be filtered ===\n";
$_SESSION['user_id'] = 999;
$auditCount = fn(string $action) => (int)Database::fetchValue('SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id=? AND action=?', [$T, $action]);
Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, 'AuditCat')", [$T]);
$acat = (int)Database::lastInsertId();
$aid = ProductModel::create(['category_id' => $acat, 'name' => 'Audited', 'cost_price' => 5000, 'selling_price' => 9000, 'unit' => 'pieces', 'reorder_level' => 1, 'initial_quantity' => 10]);
ProductModel::update($aid, ['category_id' => $acat, 'name' => 'Audited', 'cost_price' => 5000, 'selling_price' => 9500, 'unit' => 'pieces', 'reorder_level' => 1]);
$upd = Database::fetchOne("SELECT before_json, after_json FROM tenant_audit_log WHERE tenant_id=? AND action='product.update' AND entity_id=?", [$T, $aid]);
check('a product price change is recorded with the old and new price',
    $upd && json_decode($upd['before_json'], true)['selling_price'] == 9000 && json_decode($upd['after_json'], true)['selling_price'] == 9500);
[$cok, $cid] = CustomerModel::create(['name' => 'Audit Cust', 'phone' => '0803']);
CustomerModel::update($cid, ['name' => 'Audit Cust 2', 'phone' => '0803']);
CustomerModel::delete($cid);
check('customer create, update and delete are each recorded', $auditCount('customer.create') === 1 && $auditCount('customer.update') === 1 && $auditCount('customer.delete') === 1);
ProductModel::softDelete($aid);
check('a product delete is recorded with what it was', $auditCount('product.delete') === 1);
ExpenseModel::create('Rent', 100000, date('Y-m-d'), 'july');
$eid = (int)Database::fetchValue('SELECT MAX(id) FROM expenses WHERE tenant_id=?', [$T]);
ExpenseModel::update($eid, 'Rent', 120000, date('Y-m-d'), 'july');
ExpenseModel::delete($eid);
check('expense create, edit and delete are recorded', $auditCount('expense.create') === 1 && $auditCount('expense.update') === 1 && $auditCount('expense.delete') === 1);
check('a stock adjustment is recorded', (function () use ($T, $aid, $auditCount) {
    Database::query("UPDATE products SET is_deleted=0 WHERE id=?", [$aid]);
    InventoryModel::adjust($aid, -1, 'breakage');
    return $auditCount('stock.adjust') === 1;
})());
$f = fn(array $x) => AuditModel::all($x, 1, $T)['pagination']['total'];
check('filter by category returns only that category', $f(['category' => 'customer']) === 3 && $f(['category' => 'expense']) === 3);
check('filter by kind: deleted or voided', $f(['kind' => 'delete']) === 3 /* product, customer, expense */, 'n=' . $f(['kind' => 'delete']));
check('filter by who', $f(['actor_id' => 999]) >= 10 && $f(['actor_id' => 12345]) === 0);
check('filter by record number', $f(['category' => 'product', 'entity_id' => $aid]) >= 3);
check('free-text search finds a value inside the change', $f(['q' => 'Audit Cust 2']) === 2);
check('date range excludes yesterday', $f(['from' => date('Y-m-d'), 'to' => date('Y-m-d')]) >= 10 && $f(['to' => date('Y-m-d', strtotime('-2 days'))]) === 0);
check('categories list names what is present', isset(AuditModel::categories($T)['customer']) && AuditModel::categories($T)['customer'] === 'Customers');

echo "\n=== B: reorder suggestions fire on low stock, auto-draft groups by supplier ===\n";
$lowP = makeProduct($T, 'LowThing', 2, 10);   // 2 on hand, reorder at 10 → below
$okP  = makeProduct($T, 'FineThing', 500, 10); // plenty
Database::query("INSERT INTO suppliers (tenant_id, name) VALUES (?, 'ACME')", [$T]);
$sup = (int)Database::lastInsertId();
// Give LowThing a supplier history so auto-draft can place it.
PurchaseOrderModel::create($sup, '', null, [['product_id'=>$lowP,'quantity'=>1,'unit_cost'=>60]], $T);
$sugg = ReorderModel::suggestions($T);
$ids  = array_column($sugg, 'product_id');
check('low product suggested', in_array($lowP, $ids), 'ids=' . implode(',', $ids));
check('well-stocked product NOT suggested', !in_array($okP, $ids));
$row = array_values(array_filter($sugg, fn($s) => $s['product_id'] === $lowP))[0];
check('suggested qty tops up above current', $row['suggested_qty'] > 0, 'qty=' . $row['suggested_qty']);
check('preferred supplier resolved', $row['supplier_id'] === $sup);
$posBefore = (int)Database::fetchValue('SELECT COUNT(*) FROM purchase_orders WHERE tenant_id=?', [$T]);
[$created, $skipped] = ReorderModel::autoDraft($T);
check('auto-draft created a PO', $created >= 1, "created={$created}");
check('draft PO persisted', (int)Database::fetchValue('SELECT COUNT(*) FROM purchase_orders WHERE tenant_id=?', [$T]) > $posBefore);

echo "\n=== C: job queue enqueues, claims, runs & retries ===\n";
$jid = JobModel::enqueue('__test__', ['n' => 1], $T);
check('job enqueued pending', Database::fetchValue('SELECT status FROM jobs WHERE id=?', [$jid]) === 'pending');
$claimed = JobModel::claimNext();
check('claimNext returns a job', $claimed !== null);
check('claimed job marked running + attempt counted', $claimed && (int)$claimed['attempts'] === 1);
JobModel::markFailed((int)$jid, 'boom', 1);
$after = Database::fetchOne('SELECT status, run_after FROM jobs WHERE id=?', [$jid]);
check('retry re-queues as pending with backoff', $after['status'] === 'pending' && strtotime($after['run_after']) > time());
JobModel::markFailed((int)$jid, 'boom', 5);
check('exhausted retries park as failed', Database::fetchValue('SELECT status FROM jobs WHERE id=?', [$jid]) === 'failed');
JobModel::markDone((int)$jid);
check('markDone sets done', Database::fetchValue('SELECT status FROM jobs WHERE id=?', [$jid]) === 'done');

echo "\n=== D: notification digest enqueues once, throttled per day ===\n";
NotificationModel::save(['email_to' => 'owner@x.test', 'low_stock' => 1, 'near_expiry' => 0, 'daily_summary' => 0], $T);
$q1 = NotificationModel::enqueueDigests($T);   // LowThing is below reorder → 1 email
check('first sweep enqueues low-stock email', $q1 >= 1, "queued={$q1}");
$emailJobs = (int)Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE tenant_id=? AND type='email'", [$T]);
check('an email job exists', $emailJobs >= 1);
$q2 = NotificationModel::enqueueDigests($T);   // same day → throttled
check('second sweep same day enqueues nothing', $q2 === 0, "queued={$q2}");

echo "\n=== E: API tokens hash at rest, resolve, scope, revoke ===\n";
[$plain, $tokId] = ApiTokenModel::create('Test token', 'read', $T);
check('plaintext has prefix', str_starts_with($plain, ApiTokenModel::PREFIX));
$stored = Database::fetchOne('SELECT token_hash, last_four FROM api_tokens WHERE id=?', [$tokId]);
check('stored as sha256 hash, not plaintext', $stored['token_hash'] === hash('sha256', $plain) && $stored['token_hash'] !== $plain);
check('only last 4 kept', $stored['last_four'] === substr($plain, -4));
$resolved = ApiTokenModel::resolve($plain);
check('valid token resolves to tenant', $resolved && (int)$resolved['tenant_id'] === $T);
check('read scope present, write absent', ApiTokenModel::hasScope($resolved, 'read') && !ApiTokenModel::hasScope($resolved, 'write'));
check('garbage token rejected', ApiTokenModel::resolve('bizlq_deadbeef') === null);
ApiTokenModel::revoke($tokId, $T);
check('revoked token no longer resolves', ApiTokenModel::resolve($plain) === null);

echo "\n=== F: SMB tenant is untouched (INV-1) ===\n";
$S = makeTenant('smb', 'smb');
$_SESSION['tenant_id'] = $S;
AuditModel::log('smb.action', 'x', 1, null, ['a' => 1]);
check('audit is written on every plan, small shops too (WA-T03)', (int)Database::fetchValue('SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id=?', [$S]) === 1);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
