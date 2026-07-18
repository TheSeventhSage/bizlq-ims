<?php
require_once __DIR__ . '/../src/bootstrap.php';

$token = (string)($_GET['token'] ?? '');
$row = $token !== '' ? Database::fetchOne(
    'SELECT ev.*, u.username, u.tenant_id
     FROM email_verifications ev
     JOIN users u ON u.id = ev.user_id
     WHERE ev.token = ? AND ev.used_at IS NULL AND ev.expires_at > NOW()
     LIMIT 1',
    [$token]
) : null;

if ($row) {
    Database::beginTransaction();
    try {
        Database::query('UPDATE users SET email_verified = 1 WHERE id = ?', [$row['user_id']]);
        Database::query('UPDATE email_verifications SET used_at = NOW() WHERE id = ?', [$row['id']]);
        Database::commit();
    } catch (Exception $e) {
        Database::rollback();
        Logger::error('Email verification commit failed: ' . $e->getMessage());
    }

    // Log the user in (mirrors Auth::attempt success path).
    session_regenerate_id(true);
    $_SESSION['user_id']       = (int)$row['user_id'];
    $_SESSION['username']      = $row['username'];
    $_SESSION['tenant_id']     = (int)$row['tenant_id'];
    $_SESSION['last_activity'] = time();

    // Trial is now active, so they can enter the app straight away.
    $days = Plan::trialDaysLeft();
    Flash::success('Email verified! Your free trial has started' . ($days !== null ? " — {$days} day(s) remaining." : '.'));
    redirect('index.php');
}

// Invalid or expired token.
http_response_code(400);
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-900">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Verification failed — BIZLQ</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
</head>
<body class="h-full flex items-center justify-center">
  <div class="w-full max-w-sm text-center">
    <div class="text-5xl mb-4">⚠️</div>
    <h1 class="text-xl font-bold text-white mb-2">Verification link invalid</h1>
    <p class="text-slate-400 text-sm mb-6">This verification link is invalid or has expired. Verification links are valid for 24 hours.</p>
    <div class="flex gap-3 justify-center">
      <a href="<?= BASE_URL ?>/register.php" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm">Register again</a>
      <a href="mailto:support@bizlq.com" class="px-4 py-2 border border-slate-600 text-slate-300 rounded-lg text-sm hover:bg-slate-800">Contact support</a>
    </div>
  </div>
</body>
</html>
