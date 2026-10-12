<?php
/**
 * Reset password (FR-RBAC-02) - consume a one-time token and set a new password.
 * The token is validated (unused + unexpired) on both the GET form and the POST.
 */
require_once __DIR__ . '/../src/bootstrap.php';
if (Auth::check()) redirect('index.php');

/** Look up a live reset row for a raw token, or null. */
function liveReset(string $raw): ?array
{
    if ($raw === '') return null;
    return Database::fetchOne(
        'SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > NOW() LIMIT 1',
        [hash('sha256', $raw)]
    );
}

$raw   = (string)($_GET['token'] ?? ($_POST['token'] ?? ''));
$reset = liveReset($raw);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $reset) {
    $pw  = (string)($_POST['password'] ?? '');
    $pw2 = (string)($_POST['password_confirm'] ?? '');
    if (!CSRF::verify()) {
        $error = 'This page has expired. Refresh it and try again.';
    } elseif (strlen($pw) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif ($pw !== $pw2) {
        $error = 'Passwords do not match.';
    } else {
        Database::query('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?',
            [password_hash($pw, PASSWORD_BCRYPT), $reset['user_id']]);
        Database::query('UPDATE password_resets SET used_at = NOW() WHERE id = ?', [$reset['id']]);
        Flash::success('Your password has been reset. Please sign in.');
        redirect('login.php');
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-900">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Set a new password - BIZLQ</title><link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css"></head>
<body class="h-full flex items-center justify-center">
  <div class="w-full max-w-sm">
    <div class="text-center mb-8"><h1 class="text-2xl font-bold text-white">Choose a new password</h1></div>
    <?php if (!$reset): ?>
    <div class="bg-slate-800 rounded-2xl p-8 text-center">
      <div class="w-12 h-12 mx-auto rounded-full bg-red-500/20 text-red-400 flex items-center justify-center mb-4">
        <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
      </div>
      <p class="text-slate-200 text-sm">This reset link is invalid or has expired. Please request a new one.</p>
      <a href="<?= BASE_URL ?>/forgot_password.php" class="inline-block mt-6 text-sm text-blue-400 hover:underline">Request a new link</a>
    </div>
    <?php else: ?>
    <?php if ($error): ?><div class="mb-4 px-4 py-3 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm"><?= e($error) ?></div><?php endif; ?>
    <form method="POST" class="bg-slate-800 rounded-2xl p-8 space-y-5">
      <?= CSRF::field() ?>
      <input type="hidden" name="token" value="<?= e($raw) ?>">
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">New password</label>
        <input type="password" name="password" required minlength="8" autocomplete="new-password"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
               placeholder="At least 8 characters">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Confirm password</label>
        <input type="password" name="password_confirm" required minlength="8" autocomplete="new-password"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
               placeholder="Re-enter password">
      </div>
      <button type="submit" class="w-full py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg">Set new password</button>
    </form>
    <?php endif; ?>
  </div>
</body>
</html>
