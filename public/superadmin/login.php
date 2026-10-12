<?php
define('IMS_NO_TENANT_SESSION', true); // never start a tenant session here (NFR-SEC-03)
require_once __DIR__ . '/../../src/bootstrap.php';
SuperAdminAuth::start();

if (SuperAdminAuth::check()) {
    redirect('superadmin/index.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!CSRF::verify()) {
        $error = 'This page has expired. Refresh it and try again.';
    } elseif (!RateLimiter::check('sa_login:' . RateLimiter::clientIp(), 10, 300)) {
        $error = 'Too many attempts. Please wait a few minutes and try again.';
    } else {
        $username = Sanitize::string($_POST['username'] ?? '');
        $password = $_POST['password'] ?? '';
        $result   = SuperAdminAuth::attempt($username, $password);
        if ($result === true) {
            redirect('superadmin/index.php');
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
  <title>Super Admin - BIZLQ</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
</head>
<body class="h-full flex items-center justify-center">
  <div class="w-full max-w-sm">
    <div class="text-center mb-8">
      <div class="w-16 h-16 bg-red-500 rounded-2xl flex items-center justify-center mx-auto mb-4 text-white text-2xl font-bold">B</div>
      <h1 class="text-2xl font-bold text-white">BIZLQ Super Admin</h1>
      <p class="text-slate-400 mt-1">Platform control panel</p>
    </div>

    <?php if ($error): ?>
    <div class="mb-4 px-4 py-3 bg-red-900/50 border border-red-700 rounded-lg text-red-300 text-sm">
      <?= e($error) ?>
    </div>
    <?php endif; ?>

    <form method="POST" class="bg-slate-800 rounded-2xl p-8 space-y-5">
      <?= CSRF::field() ?>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Username</label>
        <input type="text" name="username" required autocomplete="username"
               value="<?= e($_POST['username'] ?? '') ?>"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white
                      placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-red-500 focus:border-transparent"
               placeholder="Enter username">
      </div>
      <div>
        <label class="block text-sm font-medium text-slate-300 mb-1.5">Password</label>
        <input type="password" name="password" required autocomplete="current-password"
               class="w-full px-4 py-2.5 bg-slate-700 border border-slate-600 rounded-lg text-white
                      placeholder-slate-400 focus:outline-none focus:ring-2 focus:ring-red-500 focus:border-transparent"
               placeholder="Enter password">
      </div>
      <button type="submit"
              class="w-full py-2.5 bg-red-600 hover:bg-red-700 text-white font-semibold rounded-lg
                     transition-colors focus:outline-none focus:ring-2 focus:ring-red-500 focus:ring-offset-2 focus:ring-offset-slate-800">
        Sign In
      </button>
    </form>
    <p class="text-center text-slate-600 text-xs mt-6">Restricted access - platform operators only.</p>
  </div>
</body>
</html>
