<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
SuperAdminAuth::start();
SuperAdminAuth::logout(); // destroys ONLY the super-admin session, not any tenant session
redirect('superadmin/login.php');
