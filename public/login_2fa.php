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

require_once VIEW_PATH . '/view_helper.php';
ob_start();
require FRONTEND_PATH . '/pages/auth/login_2fa.php';
$content = ob_get_clean();
$authTitle = 'Two-step sign-in';
require FRONTEND_PATH . '/layouts/auth.php';
