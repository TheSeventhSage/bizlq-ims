<?php
/**
 * Bootstrap - loads config, helpers, and starts the session.
 * Include this at the top of every public PHP file.
 */

require_once __DIR__ . '/../config/config.php';

// Composer autoloader (PHPMailer, etc.), if present.
if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

require_once __DIR__ . '/Helpers/Database.php';
require_once __DIR__ . '/Helpers/helpers.php';

// ── Global error logging (NFR-MAINT-02) ─────────────────────────────────────────
// One place that captures EVERY error/exception/fatal across the whole app into
// logs/app.log, regardless of which action triggered it. Registered as early as
// possible (right after Logger is defined) so nothing slips through.
if (!is_dir(LOG_PATH)) { @mkdir(LOG_PATH, 0775, true); }
ini_set('log_errors', '1');
ini_set('error_log', LOG_PATH . '/php_error.log');

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false; // respect the @-operator
    $names = [E_WARNING=>'WARNING', E_NOTICE=>'NOTICE', E_DEPRECATED=>'DEPRECATED',
              E_USER_ERROR=>'ERROR', E_USER_WARNING=>'WARNING', E_USER_NOTICE=>'NOTICE',
              E_STRICT=>'NOTICE', E_RECOVERABLE_ERROR=>'ERROR'];
    Logger::error(sprintf('PHP %s: %s in %s:%d', $names[$severity] ?? $severity, $message, $file, $line));
    return false; // also let PHP's normal handler run (dev display still works)
});

set_exception_handler(function (Throwable $e): void {
    Logger::error(sprintf('Uncaught %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(500);
        if (defined('APP_ENV') && APP_ENV !== 'development') echo 'An unexpected error occurred. Please try again.';
    }
});

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        Logger::error(sprintf('FATAL %s: %s in %s:%d', $err['type'], $err['message'], $err['file'], $err['line']));
    }
});

// Remaining helpers (Tenant, Plan, Paystack, SuperAdminAuth, …).
// Database.php and helpers.php are already loaded above; require_once makes the
// glob a no-op for them while picking up everything else in dependency-safe order.
foreach (glob(__DIR__ . '/Helpers/*.php') as $helper) {
    require_once $helper;
}

// Models
foreach (glob(__DIR__ . '/Models/*.php') as $model) {
    require_once $model;
}
// Controllers
foreach (glob(__DIR__ . '/Controllers/*.php') as $ctrl) {
    require_once $ctrl;
}

// In production, force HTTPS (respecting a reverse proxy's X-Forwarded-Proto) and
// pin it with HSTS. Gated on APP_ENV so local http://localhost dev is untouched.
if (APP_ENV === 'production') {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
             || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    if (!$isHttps && PHP_SAPI !== 'cli') {
        $host = $_SERVER['HTTP_HOST'] ?? '';
        $uri  = $_SERVER['REQUEST_URI'] ?? '/';
        header('Location: https://' . $host . $uri, true, 301);
        exit;
    }
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

// Set security headers
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
if (APP_ENV === 'production') {
    // All front-end assets are now self-hosted (public/assets/vendor: Tailwind build, Chart.js,
    // Alpine), so NO external script/style hosts remain in the CSP. 'unsafe-inline' is still present
    // for inline <script> blocks and on* event handlers + inline style attributes; 'unsafe-eval' is
    // required by the regular Alpine.js build, which evaluates every directive expression
    // (@click="...", x-show="...", x-data="{...}") via new Function() - without it every Alpine
    // interaction sitewide throws a CSP EvalError and silently does nothing (confirmed in production).
    // Dropping both needs a nonce refactor + moving inline handlers to addEventListener, and (for
    // unsafe-eval specifically) switching to the @alpinejs/csp build, which forbids inline x-data
    // object literals - a markup rewrite across every page using Alpine. Tracked as the remaining
    // Phase 10 hardening item, best done alongside the post-Enterprise UI refresh.
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'");
}

// Tenant session start. Contexts that run their own session - the super-admin
// area (separate cookie name, NFR-SEC-03) and the Paystack webhook (no session
// at all) - define IMS_NO_TENANT_SESSION before including this bootstrap so the
// tenant session is never started and the two auth domains can't collide.
if (!defined('IMS_NO_TENANT_SESSION')) {
    Auth::start();
}
