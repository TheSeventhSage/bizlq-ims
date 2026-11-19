<?php
/**
 * Customer sync panel (docs/CRM-INTEGRATION-PLAN.md Sec. 4.5): how far behind the Customers app is, what it could not
 * apply and why, and a Resend button that adds a fresh pointer so it reads that sale or customer again. Only while the
 * integration is on for this business; needs crm.manage (the Owner always has it).
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
if (!Crm::enabled()) Crm::notFound();
Auth::require();
if (!Crm::tenantEnabled()) Crm::notFound();

$tenantId = Tenant::id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    if (($_POST['action'] ?? '') === 'resend') {
        $entity = in_array($_POST['entity'] ?? '', ['sale', 'customer'], true) ? $_POST['entity'] : '';
        $id     = Sanitize::int($_POST['entity_id'] ?? 0);
        if ($entity !== '' && $id > 0 && FeedModel::resend($tenantId, $entity, $id)) {
            AuditModel::log('crm.resend', $entity, $id, null, null, $tenantId);
            Flash::success('Queued again. The Customers app reads it at its next run.');
        } else {
            Flash::error('That record could not be queued again.');
        }
    }
    redirect('customer_sync.php');
}

$st       = FeedModel::stats($tenantId);
$failures = FeedModel::failures($tenantId);
$age      = $st['oldest_pending_age_s'];
$ageText  = $age === null ? 'nothing waiting' : ($age < 90 ? $age . ' seconds' : ($age < 5400 ? round($age / 60) . ' minutes' : round($age / 3600, 1) . ' hours'));
$late     = $age !== null && $age > 900;   // the Customers app has not collected for 15 minutes

ob_start();
require FRONTEND_PATH . '/pages/customers/sync.php';
renderView('', ['pageTitle' => 'Customer sync', 'content' => ob_get_clean()]);
