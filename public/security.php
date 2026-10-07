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
$btn = 'px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold';
$inp = 'px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white';

ob_start(); ?>
<div class="max-w-2xl mx-auto space-y-4">
  <div>
    <h1 class="text-lg font-semibold text-slate-900">Security</h1>
    <p class="text-sm text-slate-500">Two-step sign-in asks for a code from an app on your phone as well as your password.</p>
  </div>

  <?php if ($newCodes): ?>
  <div class="bg-amber-50 border border-amber-300 rounded-xl p-5">
    <h2 class="text-sm font-semibold text-amber-900 mb-1">Save your recovery codes now</h2>
    <p class="text-xs text-amber-800 mb-3">Each works once if you lose your phone. They are shown only this one time.</p>
    <div class="grid grid-cols-2 gap-2 font-mono text-sm"><?php foreach ($newCodes as $c): ?><div class="bg-white border border-amber-200 rounded px-3 py-1.5"><?= e($c) ?></div><?php endforeach; ?></div>
  </div>
  <?php endif; ?>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
    <div class="flex items-center justify-between mb-3">
      <h2 class="text-sm font-semibold text-slate-800">Your two-step sign-in</h2>
      <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $enabled ? 'bg-green-100 text-green-700' : 'bg-slate-200 text-slate-600' ?>"><?= $enabled ? 'On' : 'Off' ?></span>
    </div>

    <?php if (!$enabled && !$setup): ?>
      <p class="text-sm text-slate-600 mb-3">You will need an authenticator app such as Google Authenticator, Microsoft Authenticator or Authy.</p>
      <form method="POST"><?= CSRF::field() ?><input type="hidden" name="action" value="start"><button class="<?= $btn ?>">Set up two-step sign-in</button></form>

    <?php elseif (!$enabled && $setup): ?>
      <ol class="text-sm text-slate-700 list-decimal ml-5 space-y-2 mb-4">
        <li>In your authenticator app choose <strong>Add account</strong>, then <strong>Enter a setup key</strong>.</li>
        <li>Name it <strong>BIZLQ</strong> and type this key (spaces do not matter):
          <div class="mt-1 font-mono text-base bg-slate-50 border border-slate-200 rounded px-3 py-2 select-all"><?= e(trim(chunk_split($setup, 4, ' '))) ?></div>
          <div class="text-xs text-slate-400 mt-1 break-all">Or open this link on your phone: <?= e(Totp::uri($setup, (string)($user['email'] ?: $user['username']))) ?></div></li>
        <li>Type the 6-digit code the app shows now:</li>
      </ol>
      <form method="POST" class="flex items-end gap-2">
        <?= CSRF::field() ?><input type="hidden" name="action" value="confirm">
        <input name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="7" placeholder="123456" class="<?= $inp ?> w-36 text-center tracking-widest">
        <button class="<?= $btn ?>">Turn on</button>
      </form>

    <?php else: ?>
      <p class="text-sm text-slate-600 mb-4">You have <strong><?= $codesLeft ?></strong> unused recovery code<?= $codesLeft === 1 ? '' : 's' ?>.</p>
      <div class="grid sm:grid-cols-2 gap-4">
        <form method="POST" class="space-y-2">
          <?= CSRF::field() ?><input type="hidden" name="action" value="codes">
          <label class="block text-xs font-medium text-slate-600">New recovery codes (needs your password)</label>
          <input type="password" name="password" required class="<?= $inp ?> w-full" placeholder="Password">
          <button class="px-4 py-2 border border-slate-300 rounded-lg text-sm font-semibold text-slate-700 hover:bg-slate-50">Issue new codes</button>
        </form>
        <form method="POST" class="space-y-2" data-confirm="Turn off two-step sign-in?">
          <?= CSRF::field() ?><input type="hidden" name="action" value="disable">
          <label class="block text-xs font-medium text-slate-600">Turn off (needs your password)</label>
          <input type="password" name="password" required class="<?= $inp ?> w-full" placeholder="Password">
          <button class="px-4 py-2 border border-red-300 rounded-lg text-sm font-semibold text-red-700 hover:bg-red-50">Turn off</button>
        </form>
      </div>
    <?php endif; ?>
  </div>

  <?php if (Permission::isOwner()): ?>
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-1">Require it for everyone</h2>
    <p class="text-sm text-slate-600 mb-3">When on, every user in your business is asked to set up two-step sign-in before they can use anything else.</p>
    <form method="POST" class="flex items-center gap-3">
      <?= CSRF::field() ?><input type="hidden" name="action" value="require"><input type="hidden" name="require" value="<?= $required ? '0' : '1' ?>">
      <span class="text-sm <?= $required ? 'text-green-700' : 'text-slate-500' ?>"><?= $required ? 'Required for everyone' : 'Optional' ?></span>
      <button class="px-4 py-2 border border-slate-300 rounded-lg text-sm font-semibold text-slate-700 hover:bg-slate-50"><?= $required ? 'Make optional' : 'Require for everyone' ?></button>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php
renderView('', ['pageTitle' => 'Security', 'content' => ob_get_clean()]);
