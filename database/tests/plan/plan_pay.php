<?php
// Plan PLN: plan payments, paywall and data access after expiry.
require __DIR__ . '/_plan.php';

echo "\n=== PLN-03: webhook and callback at the same instant ===\n";
$doubles = 0; $trials = 15;
for ($i = 0; $i < $trials; $i++) {
    $t = planTenant('pay' . $i, 'smb', 'free');
    Database::query("UPDATE tenants SET plan_expires_at = NULL WHERE id = ?", [$t]);
    $ref = 'plan_race_' . $t . '_' . bin2hex(random_bytes(4));
    Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?,?,?,?,'pending')", [$t, $ref, 55000000, 'pro']);
    $start = microtime(true) + 1.2;
    $procs = [];
    for ($k = 0; $k < 2; $k++) {
        $procs[] = proc_open([PHP_BINARY, __DIR__ . '/_pay_child.php', $ref, (string)$start], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$k]);
    }
    foreach ($procs as $k => $p) { stream_get_contents($pipes[$k][1]); proc_close($p); }
    $exp = Database::fetchValue('SELECT plan_expires_at FROM tenants WHERE id = ?', [$t]);
    if ($exp && strtotime($exp) > strtotime('+18 months')) $doubles++;
}
tcase('PLN-03', 'one payment extends the plan once, even when webhook and callback race (' . $trials . ' trials)', $doubles === 0, $doubles . ' of ' . $trials . ' trials gave two years', 'RV-08');

echo "\n=== PLN-04: amount not matching ===\n";
$t = planTenant('pay-amount', 'smb', 'free');
$ref = 'plan_amount_' . $t;
Database::query("INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?,?,?,?,'pending')", [$t, $ref, 55000000, 'pro']);
PaymentModel::markPaid($ref, json_encode(['event' => 'charge.success', 'data' => ['reference' => $ref, 'amount' => 100, 'currency' => 'NGN', 'status' => 'success']]));
$plan = Database::fetchValue('SELECT plan FROM tenants WHERE id = ?', [$t]);
tcase('PLN-04', 'a charge of N1.00 against a N550,000 payment does not grant Pro', $plan !== 'pro', 'plan is now ' . $plan, 'RV-09');

echo "\n=== PLN-05: gateway timeout ===\n";
$src = file_get_contents(__DIR__ . '/../../../src/Helpers/Paystack.php');
tcase('PLN-05', 'calls to Paystack have a connect and total timeout', str_contains($src, 'CURLOPT_TIMEOUT') && str_contains($src, 'CURLOPT_CONNECTTIMEOUT'), 'no CURLOPT_TIMEOUT / CURLOPT_CONNECTTIMEOUT in Paystack::request', 'RV-10');

echo "\n=== PLN-01, PLN-06: trial end and data access ===\n";
[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
$t = planTenant('pay-expired', 'smb', 'free');
Database::query("UPDATE tenants SET trial_ends_at = NOW() - INTERVAL 1 DAY, plan_expires_at = NULL WHERE id = ?", [$t]);
planUser($t, 'pp_expired');
$j = newJar(); loginAs($port, 'pp_expired', $j);
$r = http($port, 'GET', '/index.php', $j);
tcase('PLN-01', 'after the trial the app sends the owner to the payment page', in_array($r['status'], [301, 302, 303], true) && str_contains($r['location'], 'upgrade.php'), 'status ' . $r['status'] . ' to ' . $r['location']);
$r = http($port, 'GET', '/export.php', $j);
$r2 = http($port, 'GET', '/products.php', $j);
tcase('PLN-06', 'after expiry the owner can still read or export their own records', $r['status'] === 200 || $r2['status'] === 200, 'export ' . $r['status'] . ' ' . $r['location'] . '; products ' . $r2['status'] . ' ' . $r2['location'], 'RV-19');
stopTestServer($proc);
