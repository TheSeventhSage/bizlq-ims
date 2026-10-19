<?php
/**
 * Phase 10 reliability scenario tests (NFR-REL).
 *
 * Covers the pure-DB payment/notification logic WITHOUT any external calls: markPaid grants the plan
 * + queues a receipt + is idempotent; markFailed (charge.failed) records failure and never grants;
 * renewal reminders enqueue once and throttle per day. It deliberately does NOT call
 * PaymentModel::reconcilePending (a system-wide cron that hits the live Paystack API) nor the job
 * worker (which sends real email) -- those are integration-only.
 *
 *   php database/tests/reliability_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

function gw(string $ref): string {   // what Paystack sends for a real charge of this payment
    $a = (int)Database::fetchValue('SELECT amount FROM payments WHERE reference = ?', [$ref]);
    return json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref, 'amount' => $a, 'currency' => 'NGN', 'status' => 'success']]);
}
$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name','ok','detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $plan = 'free'): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,?,'none','enterprise')",
        ["__REL_TEST__ {$suffix}", "rel{$suffix}@bizlq.local", $plan]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function mkPayment(int $t, string $plan, string $status = 'pending', string $createdSql = 'NOW()'): string {
    $ref = 'REL_' . $t . '_' . uniqid();
    Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status, created_at)
                     VALUES (?,?,?,?,?,{$createdSql})",
        [$t, $ref, $plan === 'enterprise' ? 1500000 : 550000, $plan, $status]);
    return $ref;
}

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['jobs','notification_prefs','payments','tenant_audit_log','users','inventory','products','categories','tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

echo "\n=== A: markPaid grants the plan, extends expiry, queues a receipt, is idempotent ===\n";
$T = makeTenant('paid', 'free');
$_SESSION['tenant_id'] = $T;
NotificationModel::save(['email_to' => 'owner@rel.test', 'payment_receipt' => 1], $T);
$ref = mkPayment($T, 'enterprise', 'pending');
$r1 = PaymentModel::markPaid($ref, gw($ref));
check('markPaid applied', $r1['applied'] === true && $r1['plan'] === 'enterprise');
$tenant = Database::fetchOne('SELECT plan, plan_source, plan_expires_at, enterprise_eligible FROM tenants WHERE id=?', [$T]);
check('plan granted enterprise via paystack', $tenant['plan'] === 'enterprise' && $tenant['plan_source'] === 'paystack');
check('enterprise_eligible unlocked', (int)$tenant['enterprise_eligible'] === 1);
check('expiry ~1 year out', strtotime($tenant['plan_expires_at']) > strtotime('+300 days'));
check('receipt email queued', (int)Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE tenant_id=? AND type='email'", [$T]) === 1);
$r2 = PaymentModel::markPaid($ref, gw($ref));
check('second markPaid is a no-op (idempotent)', $r2['applied'] === false);
check('no duplicate receipt queued', (int)Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE tenant_id=? AND type='email'", [$T]) === 1);

echo "\n=== B: markFailed (charge.failed) records failure, never grants a plan ===\n";
$F = makeTenant('fail', 'free');
$_SESSION['tenant_id'] = $F;
$fref = mkPayment($F, 'pro', 'pending');
$fr = PaymentModel::markFailed($fref, '{"failed":1}');
check('markFailed applied', $fr['applied'] === true);
check('payment now failed', Database::fetchValue('SELECT status FROM payments WHERE reference=?', [$fref]) === 'failed');
check('plan NOT granted (still free)', Database::fetchValue('SELECT plan FROM tenants WHERE id=?', [$F]) === 'free');
check('markFailed idempotent on a non-pending row', PaymentModel::markFailed($fref)['applied'] === false);
$sref = mkPayment($F, 'pro', 'success');
check('markFailed refuses to fail a success', PaymentModel::markFailed($sref)['applied'] === false);

echo "\n=== C: reconcile sweep drives the full loop (fake verifier, tenant-scoped) ===\n";
// The sweep is now testable: we inject a FAKE verifier (no network) and scope it to this test tenant
// (so it can never touch another tenant's real payments). Three aged pending payments + one fresh.
$G = makeTenant('sweep', 'free');
$_SESSION['tenant_id'] = $G;
$refWin   = mkPayment($G, 'pro', 'pending', 'DATE_SUB(NOW(), INTERVAL 10 MINUTE)');
$refFail  = mkPayment($G, 'pro', 'pending', 'DATE_SUB(NOW(), INTERVAL 10 MINUTE)');
$refWait  = mkPayment($G, 'pro', 'pending', 'DATE_SUB(NOW(), INTERVAL 10 MINUTE)');
$refFresh = mkPayment($G, 'pro', 'pending', 'NOW()');   // too new: excluded by the 300s age gate
$fakeMap = [
    $refWin  => ['status' => true, 'data' => ['status' => 'success', 'reference' => $refWin, 'amount' => (int)Database::fetchValue('SELECT amount FROM payments WHERE reference = ?', [$refWin]), 'currency' => 'NGN']],
    $refFail => ['status' => true, 'data' => ['status' => 'failed']],
    $refWait => ['status' => true, 'data' => ['status' => 'ongoing']],
];
$fake = fn(string $ref): array => $fakeMap[$ref] ?? ['status' => true, 'data' => ['status' => 'ongoing']];

$res = PaymentModel::reconcilePending(300, 50, $fake, $G);
check('checked the 3 aged payments (fresh one excluded by age gate)', $res['checked'] === 3, 'checked=' . $res['checked']);
check('applied exactly the successful one', $res['applied'] === 1, 'applied=' . $res['applied']);
check('failed exactly the failed one', $res['failed'] === 1, 'failed=' . $res['failed']);
check('success payment is now success', Database::fetchValue('SELECT status FROM payments WHERE reference=?', [$refWin]) === 'success');
check('failed payment is now failed', Database::fetchValue('SELECT status FROM payments WHERE reference=?', [$refFail]) === 'failed');
check('ongoing payment left pending (retried next sweep)', Database::fetchValue('SELECT status FROM payments WHERE reference=?', [$refWait]) === 'pending');
check('fresh payment untouched (below age threshold)', Database::fetchValue('SELECT status FROM payments WHERE reference=?', [$refFresh]) === 'pending');
check('plan granted from the reconciled success', Database::fetchValue('SELECT plan FROM tenants WHERE id=?', [$G]) === 'pro');
check('sweep is idempotent (second run applies nothing new)', PaymentModel::reconcilePending(300, 50, $fake, $G)['applied'] === 0);

echo "\n=== D: renewal reminder enqueues once, throttled per day ===\n";
$R = makeTenant('renew', 'pro');
$_SESSION['tenant_id'] = $R;
// Expiry 3 days out; only the renewal alert on (isolate from low-stock/expiry/summary).
Database::query("UPDATE tenants SET plan_expires_at = DATE_ADD(NOW(), INTERVAL 3 DAY) WHERE id=?", [$R]);
NotificationModel::save(['email_to' => 'owner@rel.test', 'low_stock' => 0, 'near_expiry' => 0,
    'daily_summary' => 0, 'trial_ending' => 1], $R);
$q1 = NotificationModel::enqueueDigests($R);
check('renewal reminder enqueued', $q1 === 1, "queued={$q1}");
check('a renewal email job exists', (int)Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE tenant_id=? AND type='email'", [$R]) === 1);
$q2 = NotificationModel::enqueueDigests($R);
check('same-day re-run is throttled', $q2 === 0, "queued={$q2}");
// Far-off expiry does not trigger.
$R2 = makeTenant('renew2', 'pro');
$_SESSION['tenant_id'] = $R2;
Database::query("UPDATE tenants SET plan_expires_at = DATE_ADD(NOW(), INTERVAL 60 DAY) WHERE id=?", [$R2]);
NotificationModel::save(['email_to' => 'owner@rel.test', 'low_stock' => 0, 'near_expiry' => 0, 'daily_summary' => 0, 'trial_ending' => 1], $R2);
check('no reminder when expiry is far off', NotificationModel::enqueueDigests($R2) === 0);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
