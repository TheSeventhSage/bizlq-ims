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

require_once VIEW_PATH . '/view_helper.php';
ob_start();
require FRONTEND_PATH . '/pages/auth/login.php';
$content = ob_get_clean();
$authTitle = 'Sign in';
require FRONTEND_PATH . '/layouts/auth.php';
