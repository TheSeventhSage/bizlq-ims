<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Views/view_helper.php';
SuperAdminAuth::start();
SuperAdminAuth::require();

// ── Override toggle POST (FR-SA-04/05) ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();

    $tenantId = (int)($_POST['tenant_id'] ?? 0);
    $action   = $_POST['override_action'] ?? '';        // 'grant' or 'revoke'
    $expiry   = Sanitize::date($_POST['expiry_date'] ?? '');  // nullable = no expiry
    $reason   = Sanitize::string($_POST['reason'] ?? '');

    $tenant = TenantModel::find($tenantId);
    if (!$tenant) {
        http_response_code(404);
        Flash::error('Tenant not found.');
        redirect('superadmin/index.php');
    }

    // ── Customer sync (CRM) per business: the second of the two switches (plan Sec. 9.2) ───────
    if (isset($_POST['crm_action']) && Crm::enabled()) {
        if ($_POST['crm_action'] === 'enable') {
            $counts = FeedModel::enableTenant($tenantId);
            SuperAdminAuth::log('crm_enable', $tenantId, 'Switched Customer sync on (' . $counts['sales_with_phone'] . ' sale(s) and ' . $counts['customers_with_phone'] . ' customer(s) with a phone)');
            Flash::success('Customer sync switched on for ' . $tenant['business_name'] . '. Run the CRM backfill for this business to bring over its history.');
        } else {
            FeedModel::disableTenant($tenantId);
            SuperAdminAuth::log('crm_disable', $tenantId, 'Switched Customer sync off');
            Flash::success('Customer sync switched off for ' . $tenant['business_name'] . '.');
        }
        redirect('superadmin/tenant_detail.php?id=' . $tenantId);
    }

    // ── Enterprise eligibility grant (FR-TIER-03) ────────────────────────────────
    // A super admin MAY unlock the upgrade wizard for a tenant (e.g. a negotiated
    // deal). This sets enterprise_eligible ONLY and NEVER writes tenants.tier -
    // tier='enterprise' remains the wizard commit's sole right (FR-TIER-04 / INV-3).
    if (isset($_POST['eligible_action'])) {
        if ($_POST['eligible_action'] === 'grant') {
            Database::query('UPDATE tenants SET enterprise_eligible=1 WHERE id=?', [$tenantId]);
            SuperAdminAuth::log('enterprise_eligible_grant', $tenantId,
                'Granted Enterprise upgrade eligibility' . ($reason !== '' ? " - {$reason}" : ''));
            Flash::success('Enterprise eligibility granted for ' . $tenant['business_name'] . '.');
        } else {
            Database::query('UPDATE tenants SET enterprise_eligible=0 WHERE id=?', [$tenantId]);
            SuperAdminAuth::log('enterprise_eligible_revoke', $tenantId,
                'Revoked Enterprise upgrade eligibility' . ($reason !== '' ? " - {$reason}" : ''));
            Flash::success('Enterprise eligibility revoked for ' . $tenant['business_name'] . '.');
        }
        redirect('superadmin/tenant_detail.php?id=' . $tenantId);
    }

    if ($action === 'grant') {
        // One of exactly two code paths permitted to set plan='pro' (the other is the
        // Paystack webhook). plan_source='override' records that this was manual.
        Database::query(
            "UPDATE tenants SET plan='pro', plan_expires_at=?, plan_source='override' WHERE id=?",
            [$expiry ?: null, $tenantId]
        );
        SuperAdminAuth::log('override_grant', $tenantId,
            'Granted Pro' . ($expiry ? " until {$expiry}" : ' (no expiry)') . ($reason !== '' ? " - {$reason}" : ''));
        Flash::success('Pro override granted for ' . $tenant['business_name'] . '.');
    } elseif ($action === 'revoke') {
        Database::query(
            "UPDATE tenants SET plan='free', plan_expires_at=NULL, plan_source='none' WHERE id=?",
            [$tenantId]
        );
        SuperAdminAuth::log('override_revoke', $tenantId,
            'Reverted to Free' . ($reason !== '' ? " - {$reason}" : ''));
        Flash::success('Reverted ' . $tenant['business_name'] . ' to Free.');
    } else {
        Flash::error('Unknown override action.');
    }
    redirect('superadmin/tenant_detail.php?id=' . $tenantId);
}

// ── View ────────────────────────────────────────────────────────────────────────
$id     = (int)($_GET['id'] ?? 0);
$tenant = $id ? TenantModel::find($id) : null;
if (!$tenant) {
    http_response_code(404);
    ob_start();
    require FRONTEND_PATH . '/pages/superadmin/not_found.php';
    renderSuperAdmin('', ['pageTitle' => 'Not found', 'content' => ob_get_clean()]);
    exit;
}

$isPro    = TenantModel::isProRow($tenant);
$isEnt    = Tier::isEnterpriseRow($tenant);
$payments = TenantModel::payments($id);
$drillPages = ['dashboard','products','sales','inventory','expenses','financial'];

$crmCounts = Crm::enabled() ? FeedModel::counts((int)$tenant['id']) : null;
$crmOnT    = (int)($tenant['crm_enabled'] ?? 0) === 1;

ob_start();
require FRONTEND_PATH . '/pages/superadmin/tenant_detail.php';
$content = ob_get_clean();
renderSuperAdmin('', ['pageTitle' => 'Tenant - ' . $tenant['business_name'], 'content' => $content]);
