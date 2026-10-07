<?php

/**
 * IMS Application Configuration - EXAMPLE TEMPLATE
 *
 * Copy this file to config.php and fill in your real values. config.php is
 * gitignored and must NEVER be committed (it holds DB and Paystack secrets).
 */

// ─── DATABASE ─────────────────────────────────────────────────────────────────
define('DB_HOST', 'localhost');
define('DB_PORT', 3306);
define('DB_NAME', 'ims_db');
define('DB_USER', 'root');
define('DB_PASS', '');
define('DB_CHARSET', 'utf8mb4');

// ─── APPLICATION ──────────────────────────────────────────────────────────────
define('APP_NAME', 'IMS');
define('APP_ENV', 'development'); // 'production' | 'development'
define('APP_KEY', '');             // 32+ random characters; encrypts two-factor secrets. Set before anyone enables 2FA, and never change it afterwards
define('BASE_URL', 'http://localhost/ims/public'); // No trailing slash

// ─── PATHS ────────────────────────────────────────────────────────────────────
define('ROOT_PATH',    dirname(__DIR__));
define('PUBLIC_PATH',  ROOT_PATH . '/public');
define('UPLOAD_PATH',  PUBLIC_PATH . '/uploads');
define('LOG_PATH',     ROOT_PATH . '/logs');
define('SRC_PATH',     ROOT_PATH . '/src');
define('VIEW_PATH',    SRC_PATH  . '/Views');

// ─── UPLOADS ──────────────────────────────────────────────────────────────────
define('MAX_UPLOAD_SIZE', 2 * 1024 * 1024); // 2MB
define('ALLOWED_IMAGE_TYPES', ['image/jpeg', 'image/png', 'image/webp']);
define('ALLOWED_IMAGE_EXTENSIONS', ['jpg', 'jpeg', 'png', 'webp']);

// ─── SESSION ──────────────────────────────────────────────────────────────────
define('SESSION_TIMEOUT', 3600);       // seconds (1 hour)
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_DURATION', 900);       // seconds (15 minutes)

// ─── PAGINATION ───────────────────────────────────────────────────────────────
define('ITEMS_PER_PAGE', 20);

// ─── CURRENCY ─────────────────────────────────────────────────────────────────
define('CURRENCY_SYMBOL', '&#8358;'); // ₦

// ─── PAYSTACK / SUBSCRIPTION ────────────────────────────────────────────────────
// Prefer environment variables in production; never paste a live secret key here.
define('PAYSTACK_SECRET_KEY', getenv('PAYSTACK_SECRET_KEY') ?: 'sk_test_your_secret_key_here');
define('PAYSTACK_PUBLIC_KEY', getenv('PAYSTACK_PUBLIC_KEY') ?: 'pk_test_your_public_key_here');
define('PRO_PLAN_PRICE_NGN', 550000);         // hardcoded server-side (NFR-SEC-05)
define('ENTERPRISE_PLAN_PRICE_NGN', 1500000); // annual Enterprise price (superset tier); confirm real value
define('TRIAL_DAYS', 14);                     // free-trial length for new sign-ups

// ─── EMAIL (SMTP via PHPMailer) ─────────────────────────────────────────────────
define('MAIL_HOST',      getenv('MAIL_HOST')      ?: 'smtp.gmail.com');
define('MAIL_PORT',      (int)(getenv('MAIL_PORT') ?: 587));
define('MAIL_USERNAME',  getenv('MAIL_USERNAME')  ?: 'your@email.com');
define('MAIL_PASSWORD',  getenv('MAIL_PASSWORD')  ?: 'your_app_password'); // Gmail: use an App Password
define('MAIL_FROM',      getenv('MAIL_FROM')      ?: 'noreply@bizlq.com');
define('MAIL_FROM_NAME', getenv('MAIL_FROM_NAME') ?: 'BIZLQ');

// ─── ERROR REPORTING ──────────────────────────────────────────────────────────
if (APP_ENV === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

// ─── TIMEZONE ─────────────────────────────────────────────────────────────────
date_default_timezone_set('Africa/Lagos');
