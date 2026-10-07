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
Permission::require('crm.manage');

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
$lastAck  = $st['last_ack_at'] ? date('d M Y H:i', strtotime($st['last_ack_at'])) : 'never';

ob_start(); ?>
<div class="max-w-4xl">
  <p class="text-sm text-slate-500 mb-4">Every sale that carries a customer phone number, and every customer with a valid phone, is passed to the Customers app. It collects them on a schedule, so a short delay is normal. Sales are never held up by this.</p>

  <?php if ($late): ?>
  <div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-800 text-sm">The Customers app has not collected for <?= e($ageText) ?>. Sales are safe and will go across when it is running again.</div>
  <?php endif; ?>
  <?php if ($st['retention_warning']): ?>
  <div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-800 text-sm"><?= e($st['retention_warning']) ?></div>
  <?php endif; ?>

  <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-6">
    <div class="bg-white rounded-xl border border-slate-200 p-4"><p class="text-xs text-slate-500">Waiting to go across</p><p class="text-2xl font-bold <?= $st['pending'] ? 'text-amber-600' : 'text-slate-900' ?>"><?= (int)$st['pending'] ?></p></div>
    <div class="bg-white rounded-xl border border-slate-200 p-4"><p class="text-xs text-slate-500">Oldest waiting</p><p class="text-lg font-semibold text-slate-900"><?= e($ageText) ?></p></div>
    <div class="bg-white rounded-xl border border-slate-200 p-4"><p class="text-xs text-slate-500">Last heard from the Customers app</p><p class="text-lg font-semibold text-slate-900"><?= e($lastAck) ?></p></div>
    <div class="bg-white rounded-xl border border-slate-200 p-4"><p class="text-xs text-slate-500">Could not be applied</p><p class="text-2xl font-bold <?= $failures ? 'text-red-600' : 'text-slate-900' ?>"><?= count($failures) ?></p></div>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <div class="px-4 py-3 border-b border-slate-100"><h3 class="text-sm font-semibold text-slate-800">Records the Customers app could not apply</h3></div>
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Record</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Reason</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">When</th>
        <th class="px-4 py-3"></th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$failures): ?>
        <tr><td colspan="4" class="px-4 py-8 text-center text-slate-400">Nothing has failed.</td></tr>
        <?php else: foreach ($failures as $f): ?>
        <tr>
          <td class="px-4 py-3"><?= $f['entity'] === 'sale' ? 'Sale #' : 'Customer #' ?><?= (int)$f['entity_id'] ?></td>
          <td class="px-4 py-3 text-slate-600"><span class="font-mono text-xs bg-slate-100 rounded px-1.5 py-0.5"><?= e($f['code']) ?></span> <?= e((string)$f['message']) ?></td>
          <td class="px-4 py-3 text-slate-500 whitespace-nowrap"><?= e(date('d M Y H:i', strtotime($f['reported_at']))) ?></td>
          <td class="px-4 py-3 text-right">
            <form method="POST"><?= CSRF::field() ?>
              <input type="hidden" name="action" value="resend"><input type="hidden" name="entity" value="<?= e($f['entity']) ?>"><input type="hidden" name="entity_id" value="<?= (int)$f['entity_id'] ?>">
              <button type="submit" class="px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded text-xs font-medium">Resend</button>
            </form>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Customer sync', 'content' => ob_get_clean()]);
