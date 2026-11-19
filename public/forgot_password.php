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

require_once VIEW_PATH . '/view_helper.php';
ob_start();
require FRONTEND_PATH . '/pages/auth/forgot_password.php';
$content = ob_get_clean();
$authTitle = 'Reset password';
require FRONTEND_PATH . '/layouts/auth.php';
