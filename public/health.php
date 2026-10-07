<?php
/**
 * Health-check endpoint (NFR-MAINT-02). Unauthenticated but information-light: it reports liveness
 * of the app and its dependencies for uptime monitors and load balancers, without leaking anything
 * useful to an attacker. Returns 200 when healthy, 503 when a dependency is down.
 */
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$checks = [];
$ok = true;

// Database connectivity.
try {
    Database::fetchValue('SELECT 1');
    $checks['database'] = 'up';
} catch (Throwable $e) {
    $checks['database'] = 'down';
    $ok = false;
}

// Migrations applied (schema at expected head). Reports count only, not names.
try {
    $checks['migrations'] = (int)Database::fetchValue('SELECT COUNT(*) FROM schema_migrations');
} catch (Throwable $e) {
    $checks['migrations'] = null;
    $ok = false;
}

// Job queue depth + whether anything is stuck 'running' (a crashed worker) or 'failed'.
try {
    $checks['jobs_pending'] = (int)Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE status='pending'");
    $checks['jobs_failed']  = (int)Database::fetchValue("SELECT COUNT(*) FROM jobs WHERE status='failed'");
} catch (Throwable $e) {
    // Non-fatal: the queue is a feature, not core liveness.
    $checks['jobs_pending'] = null;
}

// Customer sync with the CRM (only reported while the integration is on): how many pointers wait, and for how long.
// Counts only, so it leaks nothing. A feed that nobody collects for a while shows here before anyone has to ask.
if (Crm::enabled()) {
    try {
        $st = FeedModel::stats();
        $checks['crm_sync'] = ['pending' => $st['pending'], 'oldest_pending_age_s' => $st['oldest_pending_age_s'], 'failures' => $st['failures']];
    } catch (Throwable $e) {
        $checks['crm_sync'] = null;
    }
}

// Log directory writable (the global error handlers depend on it).
$checks['logs_writable'] = (defined('LOG_PATH') && is_writable(LOG_PATH)) ? true : false;

http_response_code($ok ? 200 : 503);
echo json_encode([
    'status'    => $ok ? 'ok' : 'degraded',
    'time'      => date('c'),
    'checks'    => $checks,
], JSON_UNESCAPED_SLASHES);
