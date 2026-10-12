<?php
require_once __DIR__ . '/../src/bootstrap.php';

if (Auth::check()) {
    redirect(Auth::afterLoginTarget());
}

$error = '';
if (($_GET['error'] ?? '') === 'unverified') {
    $error = 'Your email address has not been verified. Please check your inbox.';
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::verify()) {
        $error = 'This page has expired. Refresh it and try again.';
    } elseif (!RateLimiter::check('login:' . RateLimiter::clientIp(), 10, 300)) {
        $error = 'Too many attempts from your network. Please wait a few minutes and try again.';
    } else {
        $username = Sanitize::string($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $result   = Auth::attempt($username, $password);
        if ($result === true) {
            redirect(Auth::afterLoginTarget());
        }
        if ($result === '2fa') {
            redirect('login_2fa.php');
        }
        $error = $result;
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-900" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Login - IMS</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
</head>
<body class="h-full flex items-center justify-center">
  <div class="w-full max-w-sm">
    <div class="text-center mb-8">
      <div class="w-16 h-16 bg-blue-600 rounded-2xl flex items-center justify-center mx-auto mb-4">
        <svg class="w-9 h-9 text-white" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
            d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10"/>
        </svg>
      </div>
      <h1 class="text-2xl font-bold text-white">Inventory Management</h1>
      <p class="text-slate-400 mt-1">Sign in to continue</p>
    </div>

    <?php if ($error): ?>
    <div class="mb-4 px-4 py-3 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm">
      <?= e($error) ?>
    </div>
    <?php endif; ?>

    <form method="POST" class="bg-slate-800 rounded-2xl p-8 space-y-5">
      <?= CSRF::field() ?>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Username or email</label>
        <input type="text" name="username" required autocomplete="username"
               value="<?= e($_POST['username'] ?? '') ?>"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white
                      placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent"
               placeholder="Username or email">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Password</label>
        <input type="password" name="password" required autocomplete="current-password"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white
                      placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent"
               placeholder="Enter password">
      </div>
      <button type="submit"
              class="w-full py-2.5 bg-blue-600 hover:bg-blue-700 text-white font-semibold rounded-lg
                     transition-colors focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2 focus:ring-offset-slate-800">
        Sign In
      </button>
      <p class="text-center"><a href="<?= BASE_URL ?>/forgot_password.php" class="text-sm text-slate-400 hover:text-blue-400">Forgot your password?</a></p>
    </form>
    <p class="text-center text-slate-400 text-sm mt-6">
      Don't have an account? <a href="<?= BASE_URL ?>/register.php" class="text-blue-400 hover:underline">Create account</a>
    </p>
    <p class="text-center mt-3"><a href="<?= BASE_URL ?>/landing.php" class="text-slate-500 hover:text-slate-300 text-xs">← Back to home</a></p>
  </div>
</body>
</html>
