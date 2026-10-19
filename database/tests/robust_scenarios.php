<?php
// Gate: no page fails with a server error on a missing token or junk input.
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
Database::query("UPDATE tenants SET plan = 'enterprise', plan_expires_at = NOW() + INTERVAL 30 DAY WHERE id = ?", [$T]);
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']);
$skip = ['logout.php', 'login.php', 'register.php', 'app.php', 'landing.php', 'forgot_password.php', 'reset_password.php', 'verify_email.php', 'login_2fa.php'];
$pages = array_values(array_diff(array_map('basename', glob(__DIR__ . '/../../public/*.php')), $skip));
$bad = [];
foreach ($pages as $pg) {
    $g = http($port, 'GET', '/' . $pg, $jo);
    if ($g['status'] >= 500) $bad[] = "GET {$pg} {$g['status']}";
    $p = http($port, 'POST', '/' . $pg, $jo, []);
    if ($p['status'] >= 500) $bad[] = "POST without token {$pg} {$p['status']}";
    $t = http($port, 'POST', '/' . $pg, $jo, ['csrf_token' => token($g['body']), 'action' => 'zzz', 'id' => 'x', 'sale_id' => '-1', 'quantity' => 'abc']);
    if ($t['status'] >= 500) $bad[] = "POST junk {$pg} {$t['status']}";
}
check(count($pages) . ' pages answer a missing token and junk input without a server error', !$bad, implode('; ', $bad));
$routed = ['/products', '/products/new', '/products/999999/edit', '/products/export', '/categories', '/locations', '/tax-classes', '/settings', '/products/4abc/edit', '/nope'];
$bad = [];
foreach ($routed as $path) { $r = http($port, 'GET', $path, $jo); if ($r['status'] >= 500) $bad[] = "{$path} {$r['status']}"; }
check('routed pages never answer with a server error', !$bad, implode('; ', $bad));
$noToken = http($port, 'POST', '/categories', $jo, ['name' => 'X']);
check('a routed POST without a token changes nothing', !Database::fetchValue("SELECT 1 FROM categories WHERE tenant_id = ? AND name = 'X'", [$T]), "status {$noToken['status']}");
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
