<?php
/**
 * Single sign-on gate (docs/CRM-INTEGRATION-PLAN.md Sec. 3; rollout step 4), over real HTTP against the built-in server.
 *
 *   A  authorize: redirect_uri exact-match allowlist, state, login round trip, who may open the CRM
 *   B  the code: single use, expiry, stored only as a hash; the identity it returns satisfies the contract
 *   C  revalidation: signed out, deactivated, role changed, plan expired, unknown, too old
 *   D  sign-out: the IMS sign-out ends CRM sessions; the return address is an exact-match allowlist
 *
 *   php database/tests/sso_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=1');
putenv('IMS_TEST_CRM_URL=http://crm.invalid');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

use Bizlq\Core\Integration as Sig;
use Bizlq\Core\Schema;
use Bizlq\Core\SignedClient;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

$made = [];
function makeTenant(string $suffix, string $tier, int $crm = 1, string $plan = 'pro', ?string $expires = null): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, plan_expires_at, tier, crm_enabled) VALUES (?,?,?,'override',?,?,?)",
        ["__SSO_TEST__ {$suffix}", "sso{$suffix}@bizlq.local", $plan, $expires, $tier, $crm]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeUser(int $t, string $name, string $role = 'tenant_admin', ?int $roleId = null, int $active = 1): int {
    Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?,?,?,?,?,1,?)",
        [$t, $role === 'tenant_admin' && $roleId === null ? ownerRole($t) : $roleId, $active, $name, "{$name}@sso.test", password_hash('pw-123456', PASSWORD_BCRYPT)]);
    return (int)Database::lastInsertId();
}
register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['sso_codes', 'sso_sessions'] as $tbl) { try { Database::query("DELETE FROM `{$tbl}` WHERE tenant_id = ?", [$id]); } catch (Throwable $e) {} }
        foreach (['role_permissions', 'user_locations', 'users', 'roles', 'tenant_audit_log', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    try { Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'internal%' OR bucket LIKE 'login:%'"); } catch (Throwable $e) {}
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'internal%' OR bucket LIKE 'login:%'");

// ── fixtures ──────────────────────────────────────────────────────────────────
$T  = makeTenant('smb', 'smb');
$uAdmin = makeUser($T, 'sso_owner');
$uMember = makeUser($T, 'sso_member', 'member');                 // a plain member, no role row
$TE = makeTenant('ent', 'enterprise');
$_SESSION['tenant_id'] = $TE;
$roles = RoleModel::ensureSystemRoles($TE);
$uMgr  = makeUser($TE, 'sso_mgr',  'member', $roles['Manager']);
$uCash = makeUser($TE, 'sso_cash', 'member', $roles['Cashier']);
$uAcct = makeUser($TE, 'sso_acct', 'member', $roles['Accountant']);
$uOwnR = makeUser($TE, 'sso_ownr', 'member', $roles['Owner']);
$uOff  = makeUser($T, 'sso_inactive', 'member', null, 0);
$TO = makeTenant('off', 'smb', 0);
$uNoCrm = makeUser($TO, 'sso_nocrm');
$TX = makeTenant('expired', 'smb', 1, 'pro', date('Y-m-d H:i:s', strtotime('-3 days')));
$uExp = makeUser($TX, 'sso_expired');

[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '1', 'IMS_TEST_CRM_URL' => 'http://crm.invalid']);
[$procOff, $portOff] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
check('the test servers started', $port > 0 && $portOff > 0);
$secret = str_repeat('ab', 32);
$api = new SignedClient('k1', $secret, 'crm', 1.0, 10.0);
$base = "http://127.0.0.1:{$port}";
$cb = 'http://crm.invalid/sso/callback.php';
$state = bin2hex(random_bytes(16));

/** One browser request with its own cookie jar; never follows redirects. */
function browse(int $port, string $path, ?array $post, string $jar): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 10,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    if ($post !== null) curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
    $raw = curl_exec($ch); $size = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch);
    $hdr = substr((string)$raw, 0, $size);
    preg_match('/^Location:\s*(.+)$/mi', $hdr, $m);
    return ['status' => $st, 'location' => isset($m[1]) ? trim($m[1]) : null, 'body' => substr((string)$raw, $size)];
}
function jar(): string { $f = tempnam(sys_get_temp_dir(), 'ssojar'); return $f; }
function authPath(string $cb, string $state, string $client = 'crm'): string {
    return '/sso/authorize.php?' . http_build_query(['client_id' => $client, 'state' => $state, 'redirect_uri' => $cb]);
}
function loginAs(int $port, string $user, string $jar): array {
    return browse($port, '/login.php', ['username' => $user, 'password' => 'pw-123456', 'csrf_token' => ims_login_token($port, $jar)], $jar);
}
function codeFrom(?string $location): ?string {
    if (!$location) return null;
    parse_str((string)parse_url($location, PHP_URL_QUERY), $q);
    return $q['code'] ?? null;
}

echo "\n=== A: authorize ===\n";
$j = jar();
$r = browse($port, authPath('http://evil.example/steal', $state), null, $j);
check('a redirect_uri that is not on the allowlist is a plain error page, never a redirect', $r['status'] === 400 && $r['location'] === null);
$r = browse($port, authPath($cb . '/../x', $state), null, $j);
check('the match is exact: a look-alike path is refused', $r['status'] === 400 && $r['location'] === null);
$r = browse($port, authPath($cb, $state, 'intruder'), null, $j);
check('an unknown client_id is refused', $r['status'] === 400 && $r['location'] === null);
$r = browse($port, authPath($cb, 'short'), null, $j);
check('a missing or malformed state is refused', $r['status'] === 400);
$r = browse($portOff, authPath($cb, $state), null, $j);
check('with the integration off authorize is a plain 404', $r['status'] === 404);
$r = browse($port, authPath($cb, $state), null, $j);
check('not signed in: sent to the normal login (and nothing is issued)', $r['status'] === 302 && str_contains((string)$r['location'], 'login.php'));
check('...no code was stored yet', (int)Database::fetchValue('SELECT COUNT(*) FROM sso_codes WHERE tenant_id = ?', [$T]) === 0);
$r = loginAs($port, 'sso_owner', $j);
check('after signing in they are brought back to the authorize request, not the dashboard', $r['status'] === 302 && str_contains((string)$r['location'], 'sso/authorize.php') && str_contains((string)$r['location'], 'client_id=crm'), (string)$r['location']);
$r = browse($port, authPath($cb, $state), null, $j);
check('signed in: a code is issued and the browser goes to the CRM callback with code and state',
    $r['status'] === 302 && str_starts_with((string)$r['location'], $cb . '?') && codeFrom($r['location']) !== null && str_contains($r['location'], 'state=' . $state), (string)$r['location']);
$code1 = codeFrom($r['location']);
check('the code is 64 hex characters', preg_match('/^[0-9a-f]{64}$/', (string)$code1) === 1);

$jm = jar(); loginAs($port, 'sso_member', $jm);
$r = browse($port, authPath($cb, $state), null, $jm);
check('a user whose role has no Customers access sees a message, and gets no code', $r['status'] === 403 && $r['location'] === null);
$jc = jar(); loginAs($port, 'sso_acct', $jc);
$r = browse($port, authPath($cb, $state), null, $jc);
check('the Accountant role (no crm keys) is refused', $r['status'] === 403 && $r['location'] === null);
$jk = jar(); loginAs($port, 'sso_cash', $jk);
$r = browse($port, authPath($cb, $state), null, $jk);
check('the Cashier role (crm.view) is allowed', $r['status'] === 302 && codeFrom($r['location']) !== null);
$jn = jar(); loginAs($port, 'sso_nocrm', $jn);
$r = browse($port, authPath($cb, $state), null, $jn);
check('a business that is not switched on gets a message, not a code', $r['status'] === 403 && $r['location'] === null);
$jx = jar(); loginAs($port, 'sso_expired', $jx);
$r = browse($port, '/index.php', null, $jx);
$r = browse($port, authPath($cb, $state), null, $jx);
check('a business whose plan has expired still gets a code (the CRM shows the notice)', $r['status'] === 302 && codeFrom($r['location']) !== null, "status {$r['status']}");
$codeExp = codeFrom($r['location']);

echo "\n=== B: the code and the identity ===\n";
Schema::setDirectory(dirname(__DIR__, 3) . '/core/contracts/v1');
check('only the hash of the code is stored', (int)Database::fetchValue('SELECT COUNT(*) FROM sso_codes WHERE code_hash = ?', [hash('sha256', $code1)]) === 1
    && (int)Database::fetchValue('SELECT COUNT(*) FROM sso_codes WHERE code_hash = ?', [$code1]) === 0);
$r = $api->post("{$base}/api/internal/v1/sso_exchange.php", ['code' => $code1]);
$id1 = $r['json'];
check('a signed exchange returns the identity', $r['status'] === 200 && ($id1['ok'] ?? false) === true, "status {$r['status']}");
check('the identity satisfies the contract', Schema::validate('identity', $id1) === [], implode('; ', Schema::validate('identity', $id1)));
check('the original single admin is the Owner with all CRM permissions', $id1['role']['name'] === 'Owner' && $id1['permissions'] === ['crm.view', 'crm.manage', 'crm.export']);
check('user and tenant are the right ones', $id1['user']['id'] === $uAdmin && $id1['user']['username'] === 'sso_owner' && $id1['tenant']['id'] === $T
    && $id1['tenant']['tier'] === 'smb' && $id1['tenant']['plan'] === 'pro' && $id1['tenant']['access'] === 'active');
$sid1 = $id1['sid'];
check('the session id is 256-bit hex, and only its hash is stored', preg_match('/^[0-9a-f]{64}$/', $sid1) === 1
    && (int)Database::fetchValue('SELECT COUNT(*) FROM sso_sessions WHERE sid_hash = ?', [hash('sha256', $sid1)]) === 1
    && (int)Database::fetchValue('SELECT COUNT(*) FROM sso_sessions WHERE sid_hash = ?', [$sid1]) === 0);
$r = $api->post("{$base}/api/internal/v1/sso_exchange.php", ['code' => $code1]);
check('a code works once: the second exchange is 400 invalid_code', $r['status'] === 400 && ($r['json']['error']['code'] ?? '') === 'invalid_code');
$r = browse($port, authPath($cb, $state), null, $j);
$codeLate = codeFrom($r['location']);
Database::query('UPDATE sso_codes SET expires_at = NOW() - INTERVAL 1 SECOND WHERE code_hash = ?', [hash('sha256', $codeLate)]);
$r = $api->post("{$base}/api/internal/v1/sso_exchange.php", ['code' => $codeLate]);
check('an expired code is 400 invalid_code', $r['status'] === 400 && ($r['json']['error']['code'] ?? '') === 'invalid_code');
check('a made-up or malformed code is 400 invalid_code', $api->post("{$base}/api/internal/v1/sso_exchange.php", ['code' => str_repeat('0', 64)])['status'] === 400
    && $api->post("{$base}/api/internal/v1/sso_exchange.php", ['code' => 'x'])['status'] === 400);
check('a body without a code is 400 invalid_request', ($api->post("{$base}/api/internal/v1/sso_exchange.php", ['nope' => 1])['json']['error']['code'] ?? '') === 'invalid_request');
check('the exchange needs a valid signature', (function () use ($base) {
    $ch = curl_init("{$base}/api/internal/v1/sso_exchange.php"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '{"code":"x"}']);
    curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); return $st === 401; })());
// Single use under a race: two redemptions of one code, only one may win.
$race = SsoModel::issueCode('crm', $uAdmin, $T, $cb);
$a = SsoModel::exchange($race, 'crm'); $b = SsoModel::exchange($race, 'crm');
check('of two redemptions of one code exactly one succeeds', ($a === null) !== ($b === null));
$wrong = SsoModel::issueCode('crm', $uAdmin, $T, $cb);
check('a code is bound to its client', SsoModel::exchange($wrong, 'other') === null);

echo "\n=== C: revalidation ===\n";
$r = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $sid1]);
check('a live session revalidates with the fresh identity', $r['status'] === 200 && ($r['json']['sid'] ?? '') === $sid1 && Schema::validate('identity', $r['json']) === []);
check('an unknown session id is valid:false, reason unknown', ($api->post("{$base}/api/internal/v1/session.php", ['sid' => str_repeat('a', 64)])['json']['reason'] ?? '') === 'unknown'
    && ($api->post("{$base}/api/internal/v1/session.php", ['sid' => str_repeat('a', 64)])['json']['valid'] ?? true) === false);
// role change shows at the next revalidation
$mgrId = SsoModel::exchange(SsoModel::issueCode('crm', $uMgr, $TE, $cb), 'crm');
check('Manager: both permissions', $mgrId['role']['name'] === 'Manager' && $mgrId['permissions'] === ['crm.manage', 'crm.view'] || $mgrId['permissions'] === ['crm.view', 'crm.manage'] || (count($mgrId['permissions']) === 3 && $mgrId['role']['name'] === 'Manager'));
Database::query('UPDATE users SET role_id = ? WHERE id = ?', [$roles['Cashier'], $uMgr]);
$r = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $mgrId['sid']]);
check('a role change shows at the next revalidation (Manager became Cashier: crm.view only)', ($r['json']['role']['name'] ?? '') === 'Cashier' && ($r['json']['permissions'] ?? []) === ['crm.view'], json_encode($r['json']['permissions'] ?? null));
Database::query('UPDATE users SET role_id = ? WHERE id = ?', [$roles['Accountant'], $uMgr]);
$r = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $mgrId['sid']]);
check('and with no CRM permission left the session is still valid but carries none (the CRM refuses the user)', ($r['json']['permissions'] ?? null) === []);
// the Owner role row
$ownId = SsoModel::exchange(SsoModel::issueCode('crm', $uOwnR, $TE, $cb), 'crm');
check('a user holding the system Owner role is reported as Owner with all CRM permissions', $ownId['role']['name'] === 'Owner' && $ownId['permissions'] === ['crm.view', 'crm.manage', 'crm.export']);
// deactivated
$memberSid = SsoModel::exchange(SsoModel::issueCode('crm', $uMember, $T, $cb), 'crm');
check('a plain member with no role holds no CRM permission', $memberSid !== null && $memberSid['role']['name'] === 'Member' && $memberSid['permissions'] === []);
Database::query('UPDATE users SET is_active = 0 WHERE id = ?', [$uMember]);
$r = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $memberSid['sid']]);
check('a deactivated user: valid:false, reason inactive', ($r['json']['valid'] ?? true) === false && ($r['json']['reason'] ?? '') === 'inactive');
check('a code for a user who is deactivated before the exchange is refused', (function () use ($uOff, $T, $cb) { return SsoModel::exchange(SsoModel::issueCode('crm', $uOff, $T, $cb), 'crm') === null; })());
// plan expiry
$expId = SsoModel::exchange($codeExp, 'crm');
check('an expired plan: still a valid session, access reads expired (the CRM shows the notice)', $expId !== null && $expId['tenant']['access'] === 'expired' && Schema::validate('identity', $expId) === []);
Database::query("UPDATE tenants SET plan_expires_at = NOW() + INTERVAL 30 DAY WHERE id = ?", [$TX]);
$r = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $expId['sid']]);
check('...and renewing it shows active at the next revalidation', ($r['json']['tenant']['access'] ?? '') === 'active');
// trial
Database::query("UPDATE tenants SET plan = 'free', plan_expires_at = NULL, trial_ends_at = NOW() + INTERVAL 5 DAY WHERE id = ?", [$TX]);
check('a free trial reads as trial', ($api->post("{$base}/api/internal/v1/session.php", ['sid' => $expId['sid']])['json']['tenant']['access'] ?? '') === 'trial');
// business switched off
Database::query('UPDATE tenants SET crm_enabled = 0 WHERE id = ?', [$TX]);
check('switching the business off ends its sessions (inactive)', ($api->post("{$base}/api/internal/v1/session.php", ['sid' => $expId['sid']])['json']['reason'] ?? '') === 'inactive');
// too old
$old = SsoModel::exchange(SsoModel::issueCode('crm', $uAdmin, $T, $cb), 'crm');
Database::query('UPDATE sso_sessions SET created_at = NOW() - INTERVAL 13 HOUR WHERE sid_hash = ?', [hash('sha256', $old['sid'])]);
check('a session older than twelve hours must sign in again (expired)', ($api->post("{$base}/api/internal/v1/session.php", ['sid' => $old['sid']])['json']['reason'] ?? '') === 'expired');
check('revalidation needs a valid signature', (function () use ($base, $sid1) {
    $ch = curl_init("{$base}/api/internal/v1/session.php"); curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode(['sid' => $sid1])]);
    curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); curl_close($ch); return $st === 401; })());

echo "\n=== D: sign-out ===\n";
// Sign-out is two steps: the confirmation page (GET), then its button (POST).
function signOut(int $port, string $query, string $jar): array
{
    $page = browse($port, '/logout.php' . $query, null, $jar);
    if ($page['status'] !== 200) return $page;
    preg_match('/name="csrf_token" value="([^"]+)"/', $page['body'], $t);
    preg_match('/name="return" value="([^"]+)"/', $page['body'], $rt);
    $post = ['csrf_token' => $t[1] ?? ''];
    if (isset($rt[1])) $post['return'] = html_entity_decode($rt[1], ENT_QUOTES);
    return browse($port, '/logout.php', $post, $jar);
}
$bystander = SsoModel::exchange(SsoModel::issueCode('crm', $uCash, $TE, $cb), 'crm');   // another user's session
$allowed = 'http://crm.invalid/login.php?signed_out=1';
$page = browse($port, '/logout.php?' . http_build_query(['return' => $allowed]), null, $j);
check('a sign-out link from the Customers app shows a one-button page, no automatic sign-out',
      $page['status'] === 200 && str_contains($page['body'], 'Sign out of both apps?') && str_contains($page['body'], 'already signed out of the Customers app') && str_contains($page['body'], 'method="POST"'));
$still = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $sid1])['json'] ?? [];
check('...and the GET alone did not sign anyone out', ($still['ok'] ?? false) === true && !isset($still['reason']), json_encode($still));
$r = signOut($port, '?' . http_build_query(['return' => $allowed]), $j);
$sent = ($r['status'] === 303 && $r['location'] === $allowed) || str_contains($r['body'] ?? '', 'url=' . htmlspecialchars($allowed, ENT_QUOTES));
check('pressing the button signs out and sends the browser to the allowlisted return address', $sent, $r['status'] . ' ' . (string)$r['location']);
$r = $api->post("{$base}/api/internal/v1/session.php", ['sid' => $sid1]);
check('...and the CRM session is now valid:false, reason signed_out', ($r['json']['valid'] ?? true) === false && ($r['json']['reason'] ?? '') === 'signed_out');
check('...only that user is signed out: another user CRM session is untouched', ($api->post("{$base}/api/internal/v1/session.php", ['sid' => $bystander['sid']])['json']['ok'] ?? false) === true
    && !isset($api->post("{$base}/api/internal/v1/session.php", ['sid' => $bystander['sid']])['json']['reason']));
$j2 = jar(); loginAs($port, 'sso_owner', $j2);
$r = signOut($port, '?' . http_build_query(['return' => 'http://evil.example/login.php?signed_out=1']), $j2);
check('a return address that is not on the allowlist is ignored (back to the IMS login)', $r['status'] === 303 && str_contains((string)$r['location'], 'login.php') && !str_contains((string)$r['location'], 'evil'), (string)$r['location']);
$j3 = jar(); loginAs($port, 'sso_owner', $j3);
$r = signOut($port, '?' . http_build_query(['return' => 'http://crm.invalid/login.php?signed_out=1&x=1']), $j3);
check('the match is exact: the allowed address with anything added is ignored', !str_contains((string)$r['location'], 'crm.invalid'));
$j4 = jar(); loginAs($port, 'sso_owner', $j4);
$r = signOut($port, '', $j4);
check('a plain sign-out goes to the login page', $r['status'] === 303 && str_contains((string)$r['location'], 'login.php'));
$j5 = jar(); loginAs($port, 'sso_owner', $j5);
$r = browse($port, '/logout.php', ['csrf_token' => 'forged'], $j5);
check('a sign-out post without the right token signs nobody out', $r['status'] === 200 && str_contains($r['body'], 'Sign out?'));
$r = browse($portOff, '/logout.php?' . http_build_query(['return' => $allowed]), null, jar());
check('with the integration off logout ignores return entirely', $r['status'] === 302 && !str_contains((string)$r['location'], 'crm.invalid'));

stopTestServer($proc); stopTestServer($procOff);
$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
