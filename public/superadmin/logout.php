<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
SuperAdminAuth::start();
// Sign-out needs a POST with a token.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !CSRF::verify()) redirect('superadmin/index.php');
SuperAdminAuth::logout();
redirect('superadmin/login.php');
