<?php
require_once __DIR__ . '/../../src/bootstrap.php';
Auth::require();

// Reached only via the POSTed "Pay with Paystack" button on upgrade.php.
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('upgrade.php');
}
CSRF::require();

$tenantId = Tenant::id();

// Which plan is being purchased? Only the *choice* comes from the request; the PRICE is
// always looked up server-side (NFR-SEC-05) so it can never be tampered with.
$targetPlan = ($_POST['plan'] ?? 'pro') === 'enterprise' ? 'enterprise' : 'pro';
$amountNgn  = $targetPlan === 'enterprise'
    ? (defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000)
    : PRO_PLAN_PRICE_NGN;
$amountKobo = $amountNgn * 100;

// Paystack requires a customer email. Prefer the signed-in user's real email
// (added in migration 007), then the tenant's contact email, and only synthesize a
// stable per-tenant address as a last resort.
$contact = Database::fetchOne(
    'SELECT u.email AS user_email, t.email AS tenant_email
     FROM users u JOIN tenants t ON t.id = u.tenant_id
     WHERE u.id = ?',
    [$_SESSION['user_id']]
) ?? [];
$email = filter_var($contact['user_email'] ?? '', FILTER_VALIDATE_EMAIL)
      ?: (filter_var($contact['tenant_email'] ?? '', FILTER_VALIDATE_EMAIL)
      ?: ('tenant' . $tenantId . '@bizlq.local'));

// Reference encodes the tenant id (FR-PAY-01) and is globally unique.
$reference = 'ims_' . $tenantId . '_' . time() . '_' . bin2hex(random_bytes(4));

// Log the attempt up front as 'pending' (FR-PAY-07), recording which plan it buys so the
// webhook grants the correct level (pro vs enterprise).
Database::query(
    "INSERT INTO payments (tenant_id, reference, amount, plan, status) VALUES (?,?,?,?,'pending')",
    [$tenantId, $reference, $amountKobo, $targetPlan]   // payments.amount is kobo, like every money column
);

try {
    $resp = Paystack::initialize($email, $amountKobo, $reference);
} catch (RuntimeException $e) {
    Database::query(
        "UPDATE payments SET status='failed', gateway_response=? WHERE reference=?",
        [$e->getMessage(), $reference]
    );
    Flash::error('Could not reach the payment gateway. Please try again.');
    redirect('upgrade.php');
}

$authUrl = $resp['data']['authorization_url'] ?? null;
if (empty($resp['status']) || !$authUrl) {
    $msg = $resp['message'] ?? 'Payment could not be initialized.';
    Database::query(
        "UPDATE payments SET status='failed', gateway_response=? WHERE reference=?",
        [json_encode($resp), $reference]
    );
    Logger::error('Paystack initialize failed: ' . $msg);
    Flash::error('Payment could not be started: ' . $msg);
    redirect('upgrade.php');
}

// Redirect to Paystack's hosted checkout (external URL - not via redirect() helper,
// which prefixes BASE_URL).
header('Location: ' . $authUrl);
exit;
