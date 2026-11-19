<?php
/**
 * Account security: two-factor sign-in with an authenticator app (FR-RBAC-03). Every user manages their
 * own; the Owner can also require it for the whole business. Available to every tier.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$uid  = (int)$_SESSION['user_id'];
$user = UserModel::find($uid, Tenant::id());
$tid  = Tenant::id();
$newCodes = null;

/** Replace a user's recovery codes; returns the plain codes (shown once). */
$issueCodes = function (int $uid): array {
    Database::query('DELETE FROM user_recovery_codes WHERE user_id = ?', [$uid]);
    $codes = Totp::newRecoveryCodes();
    foreach ($codes as $c) Database::query('INSERT INTO user_recovery_codes (user_id, code_hash) VALUES (?,?)', [$uid, Totp::hashRecovery($c)]);
    return $codes;
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'start') {
        $_SESSION['totp_setup'] = Totp::generateSecret();
        redirect('security.php');
    } elseif ($action === 'confirm') {
        $secret = $_SESSION['totp_setup'] ?? '';
        $step = $secret !== '' ? Totp::verify($secret, (string)($_POST['code'] ?? '')) : null;
        if ($step === null) {
            Flash::error('That code did not match. Check the app and try again.');
            redirect('security.php');
        }
        Database::query('UPDATE users SET totp_secret = ?, totp_enabled = 1, totp_last_step = ? WHERE id = ?', [Totp::encrypt($secret), $step, $uid]);
        unset($_SESSION['totp_setup']);
        $newCodes = $issueCodes($uid);
        AuditModel::log('user.2fa_enable', 'user', $uid, null, ['two_factor' => 'on'], $tid);
        Flash::success('Two-step sign-in is on.');
        $user = UserModel::find($uid, $tid);
    } elseif ($action === 'codes') {
        if (!password_verify((string)($_POST['password'] ?? ''), (string)$user['password_hash'])) { Flash::error('That password was not right.'); redirect('security.php'); }
        $newCodes = $issueCodes($uid);
        Flash::success('New recovery codes issued. The old ones no longer work.');
    } elseif ($action === 'disable') {
        if (Auth::mustEnrollTwoFactor() || (int)Database::fetchValue('SELECT require_2fa FROM tenants WHERE id = ?', [$tid]) === 1) {
            Flash::error('Your business requires two-step sign-in, so it cannot be turned off.');
            redirect('security.php');
        }
        if (!password_verify((string)($_POST['password'] ?? ''), (string)$user['password_hash'])) { Flash::error('That password was not right.'); redirect('security.php'); }
        Database::query('UPDATE users SET totp_secret = NULL, totp_enabled = 0, totp_last_step = NULL WHERE id = ?', [$uid]);
        Database::query('DELETE FROM user_recovery_codes WHERE user_id = ?', [$uid]);
        AuditModel::log('user.2fa_disable', 'user', $uid, ['two_factor' => 'on'], ['two_factor' => 'off'], $tid);
        Flash::success('Two-step sign-in is off.');
        redirect('security.php');
    } elseif ($action === 'require') {
        if (!Permission::isOwner()) { Flash::error('Only the Owner can change this.'); redirect('security.php'); }
        $on = ($_POST['require'] ?? '') === '1' ? 1 : 0;
        if ($on && (int)$user['totp_enabled'] !== 1) { Flash::error('Turn it on for your own account first.'); redirect('security.php'); }
        Database::query('UPDATE tenants SET require_2fa = ? WHERE id = ?', [$on, $tid]);
        AuditModel::log('tenant.2fa_required', 'tenant', $tid, null, ['require_2fa' => $on], $tid);
        Flash::success($on ? 'Everyone must now use two-step sign-in. Each person is asked to set it up at their next page.' : 'Two-step sign-in is optional again.');
        redirect('security.php');
    }
}

$enabled   = (int)$user['totp_enabled'] === 1;
$setup     = $_SESSION['totp_setup'] ?? null;
$required  = (int)Database::fetchValue('SELECT require_2fa FROM tenants WHERE id = ?', [$tid]) === 1;
$codesLeft = $enabled ? (int)Database::fetchValue('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$uid]) : 0;

ob_start();
require FRONTEND_PATH . '/pages/admin/security.php';
renderView('', ['pageTitle' => 'Security', 'content' => ob_get_clean()]);
