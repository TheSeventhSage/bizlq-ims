<?php
/**
 * Billing scenario tests - the paid ladder Trial → Pro → Enterprise (FR-PAY, business model).
 *
 * Exercises PaymentModel::markPaid (the webhook's grant routine): a Pro payment grants Pro; an
 * Enterprise payment grants the Enterprise plan AND unlocks the wizard (enterprise_eligible=1);
 * grants are idempotent; and Plan::isPro is a superset (Enterprise satisfies Pro).
 *
 *   php database/tests/billing_scenarios.php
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
function makeTenant(string $suffix): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source) VALUES (?, ?, 'free', 'none')",
        ["__BILL_TEST__ {$suffix}", "bill{$suffix}@bizlq.local"]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makePayment(int $tid, string $plan, float $amt): string {
    $ref = 'test_' . $tid . '_' . uniqid();
    Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?,?,?,?,'pending')",
        [$tid, $ref, $amt, $plan]);
    return $ref;
}
function planOf(int $tid): array {
    return Database::fetchOne('SELECT plan, enterprise_eligible, plan_expires_at, plan_source FROM tenants WHERE id=?', [$tid]);
}

register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        try { Database::query('DELETE FROM payments WHERE tenant_id=?', [$id]); } catch (Throwable $e) {}
        try { Database::query('DELETE FROM tenants WHERE id=?', [$id]); } catch (Throwable $e) {}
    }
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});

echo "\n=== A: a Pro payment grants Pro only (eligibility untouched) ===\n";
$pro = makeTenant('pro');
$r = PaymentModel::markPaid($__r = makePayment($pro, 'pro', 550000), gw($__r));
$row = planOf($pro);
check('markPaid applied', $r['applied'] === true && $r['plan'] === 'pro');
check('plan = pro', $row['plan'] === 'pro', $row['plan']);
check('source = paystack', $row['plan_source'] === 'paystack');
check('NOT enterprise-eligible', (int)$row['enterprise_eligible'] === 0);
check('expiry ~1yr out', strtotime($row['plan_expires_at']) > strtotime('+360 days'));

echo "\n=== B: an Enterprise payment grants Enterprise AND unlocks the wizard ===\n";
$ent = makeTenant('ent');
$r = PaymentModel::markPaid($__r = makePayment($ent, 'enterprise', 1500000), gw($__r));
$row = planOf($ent);
check('markPaid applied (enterprise)', $r['applied'] === true && $r['plan'] === 'enterprise');
check('plan = enterprise', $row['plan'] === 'enterprise', $row['plan']);
check('enterprise_eligible = 1 (self-serve unlock)', (int)$row['enterprise_eligible'] === 1);

echo "\n=== C: grants are idempotent (duplicate webhook delivery) ===\n";
$ref = makePayment($ent, 'enterprise', 1500000);
$firstExpiry = planOf($ent)['plan_expires_at'];
PaymentModel::markPaid($ref, gw($ref));
$second = PaymentModel::markPaid($ref, gw($ref)); // the same payment reference sent a second time
check('second delivery is a no-op', $second['applied'] === false);

echo "\n=== D: Plan::isPro is a superset; levels resolve correctly ===\n";
$_SESSION['tenant_id'] = $ent;
check('Enterprise satisfies isPro()', Plan::isPro() === true);
check('isEnterprisePlan() true', Plan::isEnterprisePlan() === true);
check('level() = enterprise', Plan::level() === 'enterprise', Plan::level());
$_SESSION['tenant_id'] = $pro;
check('Pro isPro() true', Plan::isPro() === true);
check('Pro isEnterprisePlan() false', Plan::isEnterprisePlan() === false);
check('Pro level() = pro', Plan::level() === 'pro', Plan::level());

echo "\n=== E: an unknown reference does nothing ===\n";
check('missing reference no-op', PaymentModel::markPaid('does_not_exist', '{}')['applied'] === false);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
