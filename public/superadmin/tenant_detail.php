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
    $pageTitle = 'Not Found';
    ob_start(); ?>
    <div class="max-w-lg mx-auto text-center py-20">
      <h1 class="text-3xl font-bold text-slate-900 mb-2">404</h1>
      <p class="text-slate-600 mb-6">That tenant doesn't exist.</p>
      <a href="<?= BASE_URL ?>/superadmin/index.php" class="text-red-600 hover:underline text-sm font-medium">← Back to Tenants</a>
    </div>
    <?php
    renderSuperAdmin('', ['pageTitle' => $pageTitle, 'content' => ob_get_clean()]);
    exit;
}

$isPro    = TenantModel::isProRow($tenant);
$isEnt    = Tier::isEnterpriseRow($tenant);
$payments = TenantModel::payments($id);
$drillPages = ['dashboard','products','sales','inventory','expenses','financial'];

ob_start(); ?>
<a href="<?= BASE_URL ?>/superadmin/index.php" class="text-sm text-red-600 hover:underline mb-4 inline-block">← Back to Tenants</a>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

  <!-- Plan + override -->
  <div class="space-y-6">
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <h2 class="text-base font-bold text-slate-900 mb-1"><?= e($tenant['business_name']) ?></h2>
      <p class="text-xs text-slate-400 mb-4">Tenant #<?= $tenant['id'] ?> · joined <?= e(date('d M Y', strtotime($tenant['created_at']))) ?></p>
      <div class="space-y-2 text-sm">
        <div class="flex justify-between"><span class="text-slate-500">Plan</span>
          <span class="font-semibold <?= $isPro ? 'text-green-700' : 'text-slate-700' ?>"><?= $isPro ? 'Pro' : ucfirst($tenant['plan']) ?><?= ($tenant['plan']==='pro' && !$isPro) ? ' (expired)' : '' ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Source</span><span class="text-slate-700"><?= e($tenant['plan_source']) ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Expires</span><span class="text-slate-700"><?= $tenant['plan_expires_at'] ? e(date('d M Y', strtotime($tenant['plan_expires_at']))) : 'No expiry' ?></span></div>
      </div>
    </div>

    <!-- Override toggle (FR-SA-04/05) - confirmation + optional reason note -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <h3 class="text-sm font-semibold text-slate-800 mb-1">Manual Pro Override</h3>
      <p class="text-xs text-slate-400 mb-4">Independent of any Paystack payment. Every change is logged.</p>
      <form method="POST" data-confirm="Apply this plan override for <?= e(($tenant['business_name'])) ?>?" class="space-y-3">
        <?= CSRF::field() ?>
        <input type="hidden" name="tenant_id" value="<?= $tenant['id'] ?>">
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Expiry date (optional - blank = no expiry)</label>
          <input type="date" name="expiry_date" value="<?= e($tenant['plan_expires_at'] ? date('Y-m-d', strtotime($tenant['plan_expires_at'])) : '') ?>"
                 class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Reason (logged)</label>
          <textarea name="reason" rows="2" maxlength="1000" placeholder="Why is this override being applied?"
                    class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"></textarea>
        </div>
        <div class="flex gap-2">
          <button type="submit" name="override_action" value="grant"
                  class="flex-1 px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-medium">Grant Pro</button>
          <button type="submit" name="override_action" value="revoke"
                  class="flex-1 px-4 py-2 bg-slate-200 hover:bg-slate-300 text-slate-700 rounded-lg text-sm font-medium">Revoke</button>
        </div>
      </form>
    </div>

    <!-- Enterprise tier & eligibility (FR-TIER-02/03) - sets eligibility only, never tier -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <h3 class="text-sm font-semibold text-slate-800 mb-1">Enterprise Tier</h3>
      <p class="text-xs text-slate-400 mb-4">Independent of plan. Granting eligibility only unlocks the tenant's upgrade wizard - it never activates Enterprise (that's the wizard's job).</p>
      <div class="space-y-2 text-sm mb-4">
        <div class="flex justify-between"><span class="text-slate-500">Tier</span>
          <span class="font-semibold <?= $isEnt ? 'text-indigo-700' : 'text-slate-700' ?>"><?= $isEnt ? 'Enterprise' : 'SMB' ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Wizard eligibility</span>
          <span class="font-semibold <?= !empty($tenant['enterprise_eligible']) ? 'text-green-700' : 'text-slate-500' ?>"><?= !empty($tenant['enterprise_eligible']) ? 'Eligible' : 'Not eligible' ?></span></div>
        <?php if ($isEnt && !empty($tenant['tier_activated_at'])): ?>
        <div class="flex justify-between"><span class="text-slate-500">Activated</span><span class="text-slate-700"><?= e(date('d M Y', strtotime($tenant['tier_activated_at']))) ?></span></div>
        <?php endif; ?>
      </div>
      <?php if ($isEnt): ?>
      <p class="text-xs text-slate-500">This tenant activated Enterprise through the upgrade wizard.</p>
      <?php else: ?>
      <form method="POST" data-confirm="Change Enterprise eligibility for <?= e(($tenant['business_name'])) ?>?" class="space-y-3">
        <?= CSRF::field() ?>
        <input type="hidden" name="tenant_id" value="<?= $tenant['id'] ?>">
        <div>
          <label class="block text-xs font-medium text-slate-700 mb-1">Reason (logged)</label>
          <textarea name="reason" rows="2" maxlength="1000" placeholder="e.g. negotiated enterprise deal"
                    class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"></textarea>
        </div>
        <?php if (empty($tenant['enterprise_eligible'])): ?>
        <button type="submit" name="eligible_action" value="grant"
                class="w-full px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-medium">Grant eligibility</button>
        <?php else: ?>
        <button type="submit" name="eligible_action" value="revoke"
                class="w-full px-4 py-2 bg-slate-200 hover:bg-slate-300 text-slate-700 rounded-lg text-sm font-medium">Revoke eligibility</button>
        <?php endif; ?>
      </form>
      <?php endif; ?>
    </div>

    <?php if (Crm::enabled()): ?>
    <!-- Customer sync with the CRM, per business -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <h3 class="text-sm font-semibold text-slate-800 mb-3">Customer sync (CRM)</h3>
      <?php $crmCounts = FeedModel::counts((int)$tenant['id']); $crmOnT = (int)($tenant['crm_enabled'] ?? 0) === 1; ?>
      <div class="space-y-2 text-sm mb-3">
        <div class="flex justify-between"><span class="text-slate-500">Status</span>
          <span class="font-semibold <?= $crmOnT ? 'text-green-700' : 'text-slate-500' ?>"><?= $crmOnT ? 'On' : 'Off' ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Sales with a phone</span><span class="text-slate-700"><?= (int)$crmCounts['sales_with_phone'] ?></span></div>
        <div class="flex justify-between"><span class="text-slate-500">Customers with a valid phone</span><span class="text-slate-700"><?= (int)$crmCounts['customers_with_phone'] ?></span></div>
      </div>
      <form method="POST" data-confirm="<?= $crmOnT ? 'Switch Customer sync off' : 'Switch Customer sync on' ?> for <?= e($tenant['business_name']) ?>?">
        <?= CSRF::field() ?>
        <input type="hidden" name="tenant_id" value="<?= $tenant['id'] ?>">
        <?php if ($crmOnT): ?>
        <button type="submit" name="crm_action" value="disable" class="w-full px-4 py-2 bg-slate-200 hover:bg-slate-300 text-slate-700 rounded-lg text-sm font-medium">Switch off</button>
        <?php else: ?>
        <button type="submit" name="crm_action" value="enable" class="w-full px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-medium">Switch on</button>
        <?php endif; ?>
      </form>
    </div>
    <?php endif; ?>

    <!-- Read-only drill-in (FR-SA-03) -->
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
      <h3 class="text-sm font-semibold text-slate-800 mb-3">View tenant data (read-only)</h3>
      <div class="flex flex-wrap gap-2">
        <?php foreach ($drillPages as $dp): ?>
        <a href="<?= BASE_URL ?>/superadmin/tenant_view.php?id=<?= $tenant['id'] ?>&page=<?= $dp ?>"
           class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 rounded-lg text-xs font-medium text-slate-700 capitalize"><?= $dp ?></a>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <!-- Payment history -->
  <div class="lg:col-span-2 bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold text-slate-800">Payment History</h3></div>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Reference</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Amount</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Paid At</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Created</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php if (empty($payments)): ?>
          <tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">No payments recorded.</td></tr>
          <?php else: foreach ($payments as $p):
            $sc = ['success'=>'bg-green-100 text-green-700','pending'=>'bg-amber-100 text-amber-700','failed'=>'bg-red-100 text-red-700'][$p['status']] ?? 'bg-slate-100 text-slate-600';
          ?>
          <tr class="hover:bg-slate-50">
            <td class="px-4 py-3 font-mono text-xs text-slate-600"><?= e($p['reference']) ?></td>
            <td class="px-4 py-3 text-right font-medium"><?= money($p['amount']) ?></td>
            <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= $sc ?>"><?= ucfirst($p['status']) ?></span></td>
            <td class="px-4 py-3 text-slate-500"><?= $p['paid_at'] ? e($p['paid_at']) : '-' ?></td>
            <td class="px-4 py-3 text-slate-500"><?= e($p['created_at']) ?></td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();
renderSuperAdmin('', ['pageTitle' => 'Tenant - ' . $tenant['business_name'], 'content' => $content]);
