<?php
/** Second sign-in step: the 6-digit code from the authenticator app, or a recovery code (FR-RBAC-03). */
require_once __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) redirect(Auth::afterLoginTarget());
if (!Auth::pendingTwoFactor()) redirect('login.php');

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    if (!RateLimiter::check('login2fa:' . RateLimiter::clientIp(), 20, 300)) {
        $error = 'Too many attempts from your network. Please wait a few minutes and try again.';
    } else {
        $result = Auth::completeTwoFactor((string)($_POST['code'] ?? ''));
        if ($result === true) redirect(Auth::afterLoginTarget());
        $error = $result;
        if (!Auth::pendingTwoFactor()) { Flash::error($error); redirect('login.php'); }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-900" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Two-step sign-in - IMS</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
</head>
<body class="h-full flex items-center justify-center">
  <div class="w-full max-w-sm">
    <div class="text-center mb-8">
      <h1 class="text-2xl font-bold text-white">Check your authenticator app</h1>
      <p class="text-slate-400 mt-1">Enter the 6-digit code to finish signing in.</p>
    </div>
    <?php if ($error): ?>
    <div class="mb-4 px-4 py-3 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm"><?= e($error) ?></div>
    <?php endif; ?>
    <form method="POST" class="bg-slate-800 rounded-2xl p-8 space-y-5">
      <?= CSRF::field() ?>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Code</label>
        <input type="text" name="code" required autofocus autocomplete="one-time-code" inputmode="numeric" maxlength="20"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white tracking-widest text-center text-lg"
               placeholder="123456">
        <p class="text-xs text-slate-400 mt-2">Lost your phone? Type one of your recovery codes instead (like k3f9-a2x7). Each works once.</p>
      </div>
      <button type="submit" class="w-full py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg">Verify and sign in</button>
    </form>
    <p class="text-center mt-4"><a href="<?= BASE_URL ?>/login.php" class="text-slate-400 hover:text-white text-sm">Back to sign in</a></p>
  </div>
</body>
</html>
