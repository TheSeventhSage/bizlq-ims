<?php
/**
 * Paystack webhook - the SOLE automated path that sets tenants.plan='pro'
 * (the only other path is the super-admin override). Called by Paystack's servers,
 * never by a logged-in browser, so it carries NO auth session and relies entirely
 * on HMAC signature verification (NFR-SEC-02). Do not add Auth::require() here.
 */

// No tenant session: this is a server-to-server call (NFR-SEC-03 - keep auth domains apart).
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

// Generous per-IP throttle to blunt abuse. Legitimate Paystack traffic stays well
// under this; a rare 429 is simply retried by Paystack's at-least-once delivery.
if (!RateLimiter::check('webhook:' . RateLimiter::clientIp(), 120, 60)) {
    http_response_code(429);
    exit;
}

$payload   = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_PAYSTACK_SIGNATURE'] ?? '';

// Reject anything without a valid signature BEFORE any DB write (NFR-SEC-02).
if (!Paystack::verifySignature($payload, $signature)) {
    http_response_code(400);
    Logger::error('Paystack webhook: invalid signature');
    exit;
}

$event = json_decode($payload, true);

$eventType = $event['event'] ?? '';
$reference = $event['data']['reference'] ?? '';

try {
    if ($eventType === 'charge.success') {
        // Apply the payment: idempotent, and grants the plan it was for (pro|enterprise).
        // PaymentModel::markPaid is invoked ONLY here (plus the reconcile sweep and tests) -- it and
        // the super-admin override remain the sole writers of tenants.plan.
        PaymentModel::markPaid($reference, $payload);
    } elseif ($eventType === 'charge.failed') {
        // NFR-REL: record the failure so the tenant/sweep can see it. Grants nothing.
        PaymentModel::markFailed($reference, $payload);
    }
    // Other event types are acknowledged with 200 (Paystack stops retrying) but not acted on.
} catch (Throwable $e) {
    Logger::error('Webhook processing failed: ' . $e->getMessage());
    http_response_code(500);
    exit;
}

http_response_code(200);
echo 'OK';
