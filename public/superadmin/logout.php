<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
SuperAdminAuth::start();
// Sign-out is a POST with a token; a plain link signs nobody out.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || !CSRF::verify()) redirect('superadmin/index.php');
SuperAdminAuth::logout();
redirect('superadmin/login.php');
