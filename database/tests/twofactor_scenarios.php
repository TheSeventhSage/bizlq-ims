<?php
/**
 * Two-factor gate (FR-RBAC-03, NFR-SEC-09): TOTP per RFC 6238, secrets encrypted at rest, the sign-in
 * second step, replay and lockout protection, single-use recovery codes, and the Owner's "require it".
 *
 *   php database/tests/twofactor_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

echo "\n=== A: TOTP matches the RFC 6238 test vectors ===\n";
$rfcSecret = Totp::base32Encode('12345678901234567890');   // the RFC's ASCII secret
foreach ([59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037'] as $t => $eight) {
    check("time {$t} gives ...{$eight}", Totp::codeAt($rfcSecret, intdiv($t, 30)) === substr($eight, -6));
}
$odd = "any bytes " . chr(0) . chr(255) . chr(16);
check('base32 round trip', Totp::base32Decode(Totp::base32Encode($odd)) === $odd);
check('a generated secret is 32 base32 characters', preg_match('/^[A-Z2-7]{32}$/', Totp::generateSecret()) === 1);

echo "\n=== B: verification window and replay ===\n";
$now = 1700000000; $stepNow = intdiv($now, 30);
$code = Totp::codeAt($rfcSecret, $stepNow);
check('the current code is accepted', Totp::verify($rfcSecret, $code, null, $now) === $stepNow);
check('so is the previous step (clock drift)', Totp::verify($rfcSecret, Totp::codeAt($rfcSecret, $stepNow - 1), null, $now) === $stepNow - 1);
check('two steps away is refused', Totp::verify($rfcSecret, Totp::codeAt($rfcSecret, $stepNow - 2), null, $now) === null);
check('a code already used cannot be used again', Totp::verify($rfcSecret, $code, $stepNow, $now) === null);
check('spaces are ignored, letters and short codes refused',
    Totp::verify($rfcSecret, substr($code, 0, 3) . ' ' . substr($code, 3), null, $now) === $stepNow
    && Totp::verify($rfcSecret, 'abc123', null, $now) === null && Totp::verify($rfcSecret, '12345', null, $now) === null);

echo "\n=== C: secrets are encrypted at rest ===\n";
$blob = Totp::encrypt($rfcSecret);
check('the stored value does not contain the secret', strpos($blob, $rfcSecret) === false && strpos(base64_decode($blob), $rfcSecret) === false);
check('it decrypts back', Totp::decrypt($blob) === $rfcSecret);
$tampered = base64_encode(substr(base64_decode($blob), 0, -1) . 'x');
check('a tampered value is rejected, not decrypted to garbage', Totp::decrypt($tampered) === null);
check('two encryptions of the same secret differ (random IV)', Totp::encrypt($rfcSecret) !== $blob);

echo "\n=== D: the sign-in second step ===\n";
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES ('__2FA_TEST__','2fa@bizlq.local','pro','override','smb')");
$T = (int)Database::lastInsertId();
register_shutdown_function(function () use ($T) {
    try { Database::query('DELETE FROM user_recovery_codes WHERE user_id IN (SELECT id FROM users WHERE tenant_id = ?)', [$T]); } catch (Throwable $e) {}
    foreach (['tenant_audit_log' => 'tenant_id', 'users' => 'tenant_id', 'tenants' => 'id'] as $tbl => $col) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}` = ?", [$T]); } catch (Throwable $e) {}
    }
    fwrite(STDOUT, "\nCleaned up test tenant #{$T}.\n");
});
$secret = Totp::generateSecret();
Database::query("INSERT INTO users (tenant_id, role, is_active, username, email, email_verified, password_hash, totp_secret, totp_enabled) VALUES (?, 'tenant_admin', 1, 'tfa_user', 'tfa@2fa.test', 1, ?, ?, 1)",
    [$T, password_hash('pw-123456', PASSWORD_BCRYPT), Totp::encrypt($secret)]);
$uid = (int)Database::fetchValue('SELECT LAST_INSERT_ID()');
$plainCodes = Totp::newRecoveryCodes();
foreach ($plainCodes as $c) Database::query('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?,?)', [$uid, Totp::hashRecovery($c)]);

$_SESSION = [];
check('a correct password alone does not sign in', Auth::attempt('tfa_user', 'pw-123456') === '2fa' && !Auth::check());
check('the user is parked at the second step', Auth::pendingTwoFactor());
$bad = Auth::completeTwoFactor('000000');
check('a wrong code is refused and nothing is signed in', is_string($bad) && !Auth::check());
$good = Totp::codeAt($secret, Totp::stepNow());
check('the right code signs in', Auth::completeTwoFactor($good) === true && Auth::check() && (int)$_SESSION['user_id'] === $uid);
$_SESSION = [];
Auth::attempt('tfa_user', 'pw-123456');
check('the same code cannot be replayed', is_string(Auth::completeTwoFactor($good)) && !Auth::check());
$_SESSION = [];
Auth::attempt('tfa@2fa.test', 'pw-123456');
check('signing in by email reaches the same second step', Auth::pendingTwoFactor());
for ($i = 0; $i < 5; $i++) Auth::completeTwoFactor('111111');
check('five wrong codes end the attempt', !Auth::pendingTwoFactor());
$_SESSION = [];
Auth::attempt('tfa_user', 'pw-123456');
check('a recovery code signs in', Auth::completeTwoFactor($plainCodes[0]) === true && Auth::check());
$_SESSION = [];
Auth::attempt('tfa_user', 'pw-123456');
check('and works only once', is_string(Auth::completeTwoFactor($plainCodes[0])) && !Auth::check());
Database::query("INSERT INTO users (tenant_id, role, is_active, username, email, email_verified, password_hash) VALUES (?, 'member', 1, 'plain_user', 'plain@2fa.test', 1, ?)", [$T, password_hash('pw-123456', PASSWORD_BCRYPT)]);
$_SESSION = [];
check('a user with no 2FA is unaffected (signs straight in)', Auth::attempt('plain_user', 'pw-123456') === true && Auth::check());

echo "\n=== E: the Owner can require it for everyone ===\n";
$plainId = (int)Database::fetchValue("SELECT id FROM users WHERE username='plain_user'");
$_SESSION = ['user_id' => $plainId, 'tenant_id' => $T];
check('not required by default', Auth::mustEnrollTwoFactor() === false);
Database::query('UPDATE tenants SET require_2fa = 1 WHERE id = ?', [$T]);
check('once required, a user without it must enrol', Auth::mustEnrollTwoFactor() === true);
$_SESSION = ['user_id' => $uid, 'tenant_id' => $T];
check('a user who has it set up is not blocked', Auth::mustEnrollTwoFactor() === false);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
