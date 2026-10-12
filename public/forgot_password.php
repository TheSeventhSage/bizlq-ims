<?php
/**
 * Forgot password (FR-RBAC-02) - request a reset link. Anti-enumeration: always shows the
 * same confirmation whether or not the email exists. Rate-limited per IP.
 */
require_once __DIR__ . '/../src/bootstrap.php';
if (Auth::check()) redirect('index.php');

$done = false; $error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::verify()) {
        $error = 'This page has expired. Refresh it and try again.';
    } elseif (!RateLimiter::check('pwreset:' . RateLimiter::clientIp(), 5, 600)) {
        $error = 'Too many requests. Please wait a few minutes and try again.';
    } else {
        $email = Sanitize::string($_POST['email'] ?? '', 200);
        $user  = $email !== '' ? Database::fetchOne('SELECT id, tenant_id, username, email, is_active FROM users WHERE email = ?', [$email]) : null;
        if ($user && (int)$user['is_active'] === 1) {
            $raw  = bin2hex(random_bytes(32));
            $hash = hash('sha256', $raw);
            Database::query('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$user['id']]);
            Database::query(
                'INSERT INTO password_resets (tenant_id, user_id, token_hash, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))',
                [$user['tenant_id'], $user['id'], $hash]
            );
            $url = BASE_URL . '/reset_password.php?token=' . $raw;
            Mailer::sendPasswordReset($user['email'], $user['username'], $url);
        }
        $done = true; // same outcome regardless, to avoid leaking which emails exist
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-900">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Reset password - BIZLQ</title><link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css"></head>
<body class="h-full flex items-center justify-center">
  <div class="w-full max-w-sm">
    <div class="text-center mb-8">
      <h1 class="text-2xl font-bold text-white">Reset your password</h1>
      <p class="text-slate-400 mt-1">We'll email you a secure link.</p>
    </div>
    <?php if ($done): ?>
    <div class="bg-slate-800 rounded-2xl p-8 text-center">
      <div class="w-12 h-12 mx-auto rounded-full bg-green-500/20 text-green-400 flex items-center justify-center mb-4">
        <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
      </div>
      <p class="text-slate-200 text-sm">If an account exists for that email, a reset link is on its way. It expires in 1 hour.</p>
      <a href="<?= BASE_URL ?>/login.php" class="inline-block mt-6 text-sm text-blue-400 hover:underline">← Back to sign in</a>
    </div>
    <?php else: ?>
    <?php if ($error): ?><div class="mb-4 px-4 py-3 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm"><?= e($error) ?></div><?php endif; ?>
    <form method="POST" class="bg-slate-800 rounded-2xl p-8 space-y-5">
      <?= CSRF::field() ?>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Email address</label>
        <input type="email" name="email" required autocomplete="email" value="<?= e($_POST['email'] ?? '') ?>"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500"
               placeholder="you@business.com">
      </div>
      <button type="submit" class="w-full py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg">Send reset link</button>
      <p class="text-center"><a href="<?= BASE_URL ?>/login.php" class="text-sm text-slate-400 hover:text-blue-400">← Back to sign in</a></p>
    </form>
    <?php endif; ?>
  </div>
</body>
</html>
