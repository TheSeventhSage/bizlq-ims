<?php
// Sign-out is a POST; a GET only shows the one-button confirmation page.
require_once __DIR__ . '/../src/bootstrap.php';

$candidate = (string)($_POST['return'] ?? $_GET['return'] ?? '');
$return = (Crm::enabled() && Crm::logoutReturnAllowed($candidate)) ? $candidate : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && CSRF::verify()) {
    // Signing out of the IMS also ends this user's Customers app sessions.
    if (Crm::enabled()) {
        try {
            if (!empty($_SESSION['user_id'])) SsoModel::revokeUser((int)$_SESSION['user_id']);
        } catch (Throwable $e) {
            Logger::error('Could not end SSO sessions at sign-out: ' . $e->getMessage());
        }
    }
    Auth::logout();
    if ($return !== '') { header('Location: ' . $return, true, 303); exit; }
    header('Location: ' . BASE_URL . '/login.php', true, 303);
    exit;
}

// Already signed out: nothing to confirm.
if (!Auth::check()) {
    if ($return !== '') { header('Location: ' . $return); exit; }
    redirect('login.php');
}
$fromCrm = $return !== '';
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Sign out · BIZLQ Inventory</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
</head>
<body class="min-h-screen bg-shell flex items-center justify-center px-4">
  <main class="w-full max-w-sm bg-surface rounded-2xl border border-line shadow-sm p-8 text-center">
    <h1 class="text-xl font-bold text-ink"><?= $fromCrm ? 'Sign out of both apps?' : 'Sign out?' ?></h1>
    <?php if ($fromCrm): ?>
      <p class="mt-3 text-sm text-ink-2">You are already signed out of the Customers app. Press the button to sign out of the inventory app too.</p>
      <p class="mt-2 text-xs text-ink-3">If you close this page you stay signed in here, and the Customers app will sign you straight back in.</p>
    <?php else: ?>
      <p class="mt-3 text-sm text-ink-2">You will need your password to sign in again.</p>
    <?php endif; ?>
    <form method="POST" action="<?= BASE_URL ?>/logout.php" class="mt-6 space-y-3">
      <?= CSRF::field() ?>
      <?php if ($fromCrm): ?><input type="hidden" name="return" value="<?= e($return) ?>"><?php endif; ?>
      <button type="submit" class="w-full rounded-lg bg-primary px-4 py-2.5 text-sm font-semibold text-primary-fg hover:bg-primary-strong">Sign out</button>
      <a href="<?= BASE_URL ?>/index.php" class="block text-sm text-ink-3 hover:text-ink">Stay signed in</a>
    </form>
  </main>
</body>
</html>
