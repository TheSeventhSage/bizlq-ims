<?php
// Gate: the Settings module over real HTTP (first routed module).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function http(int $port, string $method, string $path, string $jar, array $post = []): array
{
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    return ['status' => $st, 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function login(int $port, string $user): string
{
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    $page = http($port, 'GET', '/login.php', $jar);
    preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $m);
    http($port, 'POST', '/login.php', $jar, ['username' => $user, 'password' => 'pw-123456', 'csrf_token' => $m[1] ?? '']);
    return $jar;
}
function token(string $html): string { return preg_match('/name="csrf_token" value="([^"]+)"/', $html, $m) ? $m[1] : ''; }

$T = 0;
register_shutdown_function(function () use (&$T) {
    if (!$T) return;
    foreach (['tenant_settings', 'tenant_audit_log', 'role_permissions', 'roles', 'users', 'tenants'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE " . ($tbl === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$T]); } catch (Throwable) {}
    }
});
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES ('__SETTINGS__', ?, 'pro', 'override', 'smb')", ['set' . uniqid() . '@bizlq.local']);
$T = (int)Database::lastInsertId();
$_SESSION['tenant_id'] = $T;
$roles = RoleModel::ensureSystemRoles($T);
$pw = password_hash('pw-123456', PASSWORD_BCRYPT);
$owner = 'set_own_' . substr(uniqid(), -6); $cashier = 'set_cash_' . substr(uniqid(), -6);
Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, ?, ?, 1, ?)", [$T, $roles['Owner'], $owner, $owner . '@t.test', $pw]);
Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, ?, ?, 1, ?)", [$T, $roles['Cashier'], $cashier, $cashier . '@t.test', $pw]);
Database::query("DELETE FROM rate_limits");

[$proc, $port] = startTestServer();
echo "\n=== S1: viewing ===\n";
$jo = login($port, $owner);
$r = http($port, 'GET', '/settings', $jo);
check('the Owner sees the Settings page inside the app shell', $r['status'] === 200 && str_contains($r['body'], 'Require two-step sign-in') && str_contains($r['body'], 'Cash difference that needs approval') && str_contains($r['body'], '<aside'), 'status ' . $r['status']);
preg_match("/script-src 'self' 'nonce-([A-Za-z0-9_-]+)'/", $r['head'], $hn);
preg_match_all('/<script[^>]*nonce="([^"]+)"/', $r['body'], $bn);
check('any inline script on the page carries the nonce the kernel sent', !empty($hn[1]) && count(array_diff(array_unique($bn[1]), [$hn[1]])) === 0, 'header ' . ($hn[1] ?? '-') . ', page ' . implode(',', array_unique($bn[1])));
\CurrentContext::set(new \Bizlq\Core\Kernel\Context(1, 1, \Bizlq\Core\Kernel\Abilities::none(), \Bizlq\Core\Kernel\Settings::empty(), new \Bizlq\Core\Kernel\FixedClock(), 'active', [], [], [], '', 'probeNonce123'));
check('old layout code prints the routed request nonce (csp_nonce bridge)', csp_nonce() === 'probeNonce123');
\CurrentContext::set(null);
check('exactly one CSP header, no unsafe-inline styles', preg_match_all('/^content-security-policy:/mi', $r['head']) === 1 && !str_contains($r['head'], "'unsafe-inline'"));
$jc = login($port, $cashier);
$before = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'permission.denied'", [$T]);
$r = http($port, 'GET', '/settings', $jc);
$after = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'permission.denied'", [$T]);
check('a Cashier gets a real 403, and it is audited (on a small-shop plan too)', $r['status'] === 403 && $after === $before + 1, "status {$r['status']}, denials {$before} -> {$after}");
check('signed out: sent to sign in', http($port, 'GET', '/settings', tempnam(sys_get_temp_dir(), 'jar'))['status'] === 302);

echo "\n=== S2: saving ===\n";
$page = http($port, 'GET', '/settings', $jo);
$r = http($port, 'POST', '/settings', $jo, ['security__require_2fa' => '1', 'cash__variance_threshold' => '1500.50']);
check('a post without the form token is refused', $r['status'] === 403 && (int)Database::fetchValue('SELECT COUNT(*) FROM tenant_settings WHERE tenant_id = ?', [$T]) === 0);
$r = http($port, 'POST', '/settings', $jo, ['csrf_token' => token($page['body']), 'security__require_2fa' => '0', 'cash__variance_threshold' => 'abc']);
check('an invalid amount saves nothing and says why', $r['status'] === 422 && str_contains($r['body'], 'not a valid amount') && (int)Database::fetchValue('SELECT COUNT(*) FROM tenant_settings WHERE tenant_id = ?', [$T]) === 0);
$r = http($port, 'POST', '/settings', $jo, ['csrf_token' => token($page['body']), 'security__require_2fa' => '0', 'cash__variance_threshold' => '1,500.50']);
$stored = array_column(Database::fetchAll('SELECT `key`, `value` FROM tenant_settings WHERE tenant_id = ?', [$T]), 'value', 'key');
check('a changed value is saved (N1,500.50 is 150050 kobo); an unchanged one is not stored', $r['status'] === 303 && $stored === ['cash.variance_threshold' => '150050'], json_encode($stored));
check('other pages read the same value', \CashUpModel::threshold($T) === 150050 && \Ims\Modules\Settings\SettingsService::valueOf($T, 'security.require_2fa') === false);
$audits = Database::fetchAll("SELECT before_json, after_json, actor_name FROM tenant_audit_log WHERE tenant_id = ? AND action = 'setting.change' ORDER BY id", [$T]);
check('the change is audited with before, after and who', count($audits) === 1 && $audits[0]['actor_name'] === $owner && str_contains($audits[0]['after_json'], '150050') && str_contains($audits[0]['before_json'], '"value":0'), count($audits) . ' row(s)');
$r2 = http($port, 'GET', '/settings', $jo);
$again = http($port, 'GET', '/settings', $jo)['body'];
check('the saved flash message shows once', str_contains($r2['body'], 'Settings saved.') && !str_contains($again, 'Settings saved.'));
$page = http($port, 'GET', '/settings', $jo);
http($port, 'POST', '/settings', $jo, ['csrf_token' => token($page['body']), 'security__require_2fa' => '0', 'cash__variance_threshold' => '1500.50']);
check('saving unchanged values writes no audit row', (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'setting.change'", [$T]) === 1);

echo "\n=== S3: one source of truth and the 2FA gate ===\n";
setting($T, 'cash.variance_threshold', 99900);
$r = http($port, 'GET', '/settings', $jo);
preg_match('/<input[^>]*cash__variance_threshold[^>]*>/', $r['body'], $im);
check('a value changed elsewhere shows on the Settings page', str_contains($im[0] ?? '', 'value="999.00"'), $im[0] ?? 'input not found');
check('the old tenant columns are gone', !Database::fetchValue("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'tenants' AND column_name IN ('require_2fa','cash_variance_threshold','operating_mode','vat_inclusive')"));
$page = http($port, 'GET', '/settings', $jo);
http($port, 'POST', '/settings', $jo, ['csrf_token' => token($page['body']), 'security__require_2fa' => '1', 'cash__variance_threshold' => '999.00']);
$r = http($port, 'GET', '/settings', $jo);
check('turning on required 2FA sends a user without it to set it up, on routed pages too', $r['status'] === 302 && str_contains($r['head'], 'security.php') && \Ims\Modules\Settings\SettingsService::valueOf($T, 'security.require_2fa') === true);
setting($T, 'security.require_2fa', false);

echo "\n=== S4: signed-in rules (same as Auth::require) ===\n";
$jx = login($port, $cashier);
Database::query('UPDATE users SET is_active = 0 WHERE username = ?', [$cashier]);
$r = http($port, 'GET', '/settings', $jx);
check('a user deactivated after signing in is signed out', $r['status'] === 302 && str_contains($r['head'], 'login.php') && http($port, 'GET', '/settings', $jx)['status'] === 302);
Database::query('UPDATE users SET is_active = 1 WHERE username = ?', [$cashier]);
Database::query("UPDATE tenants SET plan = 'free', trial_ends_at = NOW() - INTERVAL 1 DAY WHERE id = ?", [$T]);
$r = http($port, 'GET', '/settings', $jo);
check('an expired business can still read its settings (read-only, RV-19)', $r['status'] === 200 && str_contains($r['body'], 'read-only'));
$r = http($port, 'POST', '/settings', $jo, ['csrf_token' => token($r['body']), 'security__require_2fa' => '1']);
check('...but a write is sent to the plan page', str_contains($r['head'] . $r['body'], 'upgrade.php'));
Database::query("UPDATE tenants SET plan = 'pro', trial_ends_at = NULL WHERE id = ?", [$T]);
stopTestServer($proc);

echo "\n=== S5: one process, two requests, no leaks ===\n";
$k = new Bizlq\Core\Kernel\Kernel(new Ims\Kernel\ImsApp());
$ownerId = (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$owner]);
$cashId = (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$cashier]);
$_SESSION = ['user_id' => $ownerId, 'tenant_id' => $T, 'csrf_token' => str_repeat('a', 64)];
$a = Bizlq\Core\Kernel\Testing::request($k, 'GET', '/settings');
$_SESSION = ['user_id' => $cashId, 'tenant_id' => $T, 'csrf_token' => str_repeat('a', 64)];
$b = Bizlq\Core\Kernel\Testing::request($k, 'GET', '/settings');
check('an Owner request then a Cashier request: the Cashier is still refused', $a->status === 200 && $b->status === 403, "{$a->status} then {$b->status}");
check('no request context lingers after a request', CurrentContext::get() === null);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
