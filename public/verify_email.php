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
    Flash::success('Email verified! Your free trial has started' . ($days !== null ? " - {$days} day(s) remaining." : '.'));
    redirect('index.php');
}

// Invalid or expired token.
http_response_code(400);

require_once VIEW_PATH . '/view_helper.php';
ob_start();
require FRONTEND_PATH . '/pages/auth/verify_email.php';
$content = ob_get_clean();
$authTitle = 'Verification failed';
require FRONTEND_PATH . '/layouts/auth.php';
