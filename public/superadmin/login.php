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

require_once VIEW_PATH . '/view_helper.php';
require FRONTEND_PATH . '/pages/superadmin/login.php';
