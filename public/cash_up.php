<?php
/**
 * Cash-up & variance approval + operating-model settings (FR-CASH, FR-RECON-10/11).
 * Enterprise-tier. Viewing/counting needs 'financials.view'; approving an over-threshold
 * variance needs 'cash.approve'; changing the operating mode needs 'settings.manage'.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('cash_up')) { Flash::error('Cash-up is an Enterprise feature.'); redirect('index.php'); }

$date = Sanitize::date($_GET['date'] ?? '') ?: date('Y-m-d');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_settings') {
        Permission::require('settings.manage');
        $mode = (string)($_POST['operating_mode'] ?? 'auto');
        if (!in_array($mode, ['auto', 'daily', 'continuous'], true) || ($mode === 'continuous' && !Tier::isEnterprise())) $mode = 'auto';
        $threshold = max(0, Sanitize::money($_POST['cash_variance_threshold'] ?? 0));
        $lock = Sanitize::date($_POST['period_lock_date'] ?? '') ?: null;
        $prev = Database::fetchOne('SELECT operating_mode, cash_variance_threshold, period_lock_date FROM tenants WHERE id = ?', [Tenant::id()]);
        Database::query(
            'UPDATE tenants SET operating_mode = ?, cash_variance_threshold = ?, period_lock_date = ? WHERE id = ?',
            [$mode, $threshold, $lock, Tenant::id()]
        );
        AuditModel::log('operating.settings_change', 'tenant', Tenant::id(), $prev,
            ['operating_mode' => $mode, 'cash_variance_threshold' => $threshold, 'period_lock_date' => $lock]);
        Flash::success('Operating settings saved.');
        redirect('cash_up.php');
    }

    if ($action === 'open') {
        $locId = Tier::feature('locations') && !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
        [$ok, $cu] = CashUpModel::open($date, Sanitize::string($_POST['shift'] ?? 'default', 40), $locId);
        $ok ? Flash::success('Cash-up opened.') : Flash::error('Could not open the cash-up.');
        redirect('cash_up.php?date=' . $date);
    }

    if ($action === 'count') {
        [$ok, $e] = CashUpModel::recordCount((int)($_POST['id'] ?? 0), Sanitize::money($_POST['counted_cash'] ?? 0), Sanitize::string($_POST['note'] ?? '', 500));
        $ok ? Flash::success('Count recorded.') : Flash::error($e);
        redirect('cash_up.php?date=' . $date);
    }

    if ($action === 'decide') {
        $id = (int)($_POST['id'] ?? 0);
        $decision = ($_POST['decision'] ?? '') === 'rejected' ? 'rejected' : 'approved';
        $cu = CashUpModel::find($id);
        if (!$cu) { Flash::error('Cash-up not found.'); redirect('cash_up.php?date=' . $date); }
        // FR-CASH-03: an over-threshold variance can only be decided by a cash.approve holder.
        // Within threshold, the operator may self-finalize (approve only).
        if (CashUpModel::requiresApproval($cu)) {
            Permission::require('cash.approve');
        } elseif ($decision === 'rejected') {
            Permission::require('cash.approve');
        }
        [$ok, $e] = CashUpModel::decide($id, $decision, Sanitize::string($_POST['reason'] ?? '', 500));
        $ok ? Flash::success($decision === 'approved' ? 'Cash-up finalized.' : 'Cash-up rejected - recount required.') : Flash::error($e);
        redirect('cash_up.php?date=' . $date);
    }
}

$tenant   = Database::fetchOne('SELECT operating_mode, period_lock_date, cash_variance_threshold FROM tenants WHERE id = ?', [Tenant::id()]);
$opMode = (string)($tenant['operating_mode'] ?? 'auto');
$continuous = $opMode === 'continuous';
$threshold  = (int)($tenant['cash_variance_threshold'] ?? 0);
$breakdown  = CashUpModel::expectedCash($date);
$existing   = Database::fetchOne(
    'SELECT * FROM cash_ups WHERE tenant_id = ? AND business_date = ? ORDER BY id',
    [Tenant::id(), $date]
);
$todays     = Database::fetchAll('SELECT * FROM cash_ups WHERE tenant_id = ? AND business_date = ? ORDER BY id', [Tenant::id(), $date]);
$history    = CashUpModel::all(max(1, (int)($_GET['page'] ?? 1)));
$cashLocs   = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
$cashRestricted = Permission::allowedLocationIds() !== null;
$locNames   = array_column($cashLocs, 'name', 'id');
$locSelect  = (count($cashLocs) > 1 || $cashRestricted)
    ? '<div><label class="block text-xs font-medium text-slate-600 mb-1">Location</label><select name="location_id" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">'
      . ($cashRestricted ? '' : '<option value="">All locations</option>')
      . implode('', array_map(fn($l) => '<option value="' . (int)$l['id'] . '">' . e($l['name']) . '</option>', $cashLocs))
      . '</select></div>'
    : '';
if ($cashRestricted) {
    // A user restricted to certain locations sees only their own drawers, not the whole business.
    $b = ['sales' => 0, 'receipts' => 0, 'refunds' => 0, 'expected' => 0];
    foreach ($cashLocs as $l) {
        $x = CashUpModel::expectedCash($date, null, (int)$l['id']);
        foreach ($b as $k => $_) $b[$k] += $x[$k];
    }
    $breakdown = $b;
    $todays    = array_values(array_filter($todays, fn($c) => !empty($c['location_id']) && Permission::canUseLocation((int)$c['location_id'])));
    $existing  = $todays[0] ?? null;
}
$canManage  = Permission::can('settings.manage');
$canApprove = Permission::can('cash.approve');

ob_start(); ?>
<div class="max-w-4xl mx-auto" x-data="{ settingsOpen:false }">
  <div class="flex items-center justify-between mb-1">
    <h1 class="text-lg font-semibold text-slate-900">Cash-up</h1>
    <?php if ($canManage): ?><button @click="settingsOpen=!settingsOpen" class="text-sm text-indigo-600 hover:underline">Operating settings</button><?php endif; ?>
  </div>
  <p class="text-sm text-slate-500 mb-5">
    Mode: <span class="font-semibold <?= $continuous ? 'text-indigo-700' : 'text-slate-700' ?>"><?= $continuous ? 'Continuous (sales never gated)' : 'Daily (open/close day)' ?></span>
    · variance threshold <?= money($threshold) ?>
    <?= $tenant['period_lock_date'] ? '· locked ≤ ' . e($tenant['period_lock_date']) : '' ?>
  </p>

  <?php if ($canManage): ?>
  <div x-show="settingsOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-5">
    <h3 class="text-sm font-semibold text-slate-700 mb-3">Operating model</h3>
    <form method="POST" class="space-y-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="save_settings">
      <div class="grid sm:grid-cols-3 gap-3">
        <label class="flex items-start gap-2 p-3 border rounded-lg cursor-pointer <?= $opMode === 'auto' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300' ?>">
          <input type="radio" name="operating_mode" value="auto" <?= $opMode === 'auto' ? 'checked' : '' ?> class="mt-1 text-indigo-600">
          <span><span class="font-semibold text-sm">Automatic</span><span class="block text-xs text-slate-500">Days close at midnight and open by themselves.</span></span>
        </label>
        <label class="flex items-start gap-2 p-3 border rounded-lg cursor-pointer <?= $opMode === 'daily' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300' ?>">
          <input type="radio" name="operating_mode" value="daily" <?= $opMode === 'daily' ? 'checked' : '' ?> class="mt-1 text-indigo-600">
          <span><span class="font-semibold text-sm">Manual</span><span class="block text-xs text-slate-500">Open a business day, trade, count, close. Sales require an open day.</span></span>
        </label>
        <label class="flex items-start gap-2 p-3 border rounded-lg cursor-pointer <?= $continuous ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300' ?>">
          <input type="radio" name="operating_mode" value="continuous" <?= $continuous ? 'checked' : '' ?> class="mt-1 text-indigo-600">
          <span><span class="font-semibold text-sm">Continuous</span><span class="block text-xs text-slate-500">Trade 24/7 - sales never blocked. Reconcile via cash-up + a period lock.</span></span>
        </label>
      </div>
      <div class="grid sm:grid-cols-2 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Variance approval threshold (₦)</label>
          <input type="number" name="cash_variance_threshold" step="0.01" min="0" value="<?= Money::input($threshold) ?>" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm text-right">
          <p class="text-xs text-slate-400 mt-1">A variance beyond this needs manager approval.</p></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Period lock date <span class="text-slate-400 font-normal">(continuous)</span></label>
          <input type="date" name="period_lock_date" value="<?= e($tenant['period_lock_date'] ?? '') ?>" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <p class="text-xs text-slate-400 mt-1">Freezes voids/returns/adjustments dated on or before it.</p></div>
      </div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save settings</button>
    </form>
  </div>
  <?php endif; ?>

  <!-- Date picker -->
  <form method="GET" class="mb-4 flex items-end gap-2">
    <div><label class="block text-xs font-medium text-slate-600 mb-1">Business date</label>
      <input type="date" name="date" value="<?= e($date) ?>" max="<?= date('Y-m-d') ?>" data-autosubmit class="px-3 py-2 border border-slate-300 rounded-lg text-sm"></div>
  </form>

  <!-- Expected cash breakdown -->
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <h3 class="text-sm font-semibold text-slate-700 mb-3">Expected drawer cash · <?= e($date) ?><?= count($cashLocs) > 1 ? ' · all locations' : '' ?></h3>
    <div class="grid sm:grid-cols-6 gap-3 text-sm">
      <div><div class="text-xs text-slate-500">Opening float</div><div class="font-semibold text-slate-900"><?= money($breakdown['float'] ?? 0) ?></div></div>
      <div><div class="text-xs text-slate-500">+ Cash sales</div><div class="font-semibold text-slate-900"><?= money($breakdown['sales']) ?></div></div>
      <div><div class="text-xs text-slate-500">+ Cash receipts</div><div class="font-semibold text-green-700"><?= money($breakdown['receipts']) ?></div></div>
      <div><div class="text-xs text-slate-500">− Cash refunds</div><div class="font-semibold text-red-600"><?= money($breakdown['refunds']) ?></div></div>
      <div><div class="text-xs text-slate-500">− Drawer expenses</div><div class="font-semibold text-red-600"><?= money($breakdown['drawer_expenses'] ?? 0) ?></div></div>
      <div class="border-l border-slate-100 pl-3"><div class="text-xs text-slate-500">Expected</div><div class="font-bold text-slate-900"><?= money($breakdown['expected']) ?></div></div>
    </div>
    <p class="text-xs text-slate-400 mt-2">Credit sales are excluded - they are receivables, not drawer cash.<?= count($cashLocs) > 1 ? ' A cash-up for one location counts the cash sales and refunds made there; customer receipts belong to the all-locations figure.' : '' ?></p>
  </div>

  <!-- Cash-ups for this date -->
  <?php foreach ($todays as $cu): $needsApproval = CashUpModel::requiresApproval($cu); ?>
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-3">
    <div class="flex items-center justify-between mb-3">
      <div class="text-sm font-semibold text-slate-700">Shift: <?= e($cu['shift']) ?><?= !empty($cu['location_id']) ? ' · ' . e($locNames[(int)$cu['location_id']] ?? 'Location') : (count($cashLocs) > 1 ? ' · All locations' : '') ?></div>
      <?= cashUpBadge($cu['status']) ?>
    </div>
    <?php if ($cu['status'] === 'open'): ?>
      <form method="POST" class="grid sm:grid-cols-4 gap-3 items-end">
        <?= CSRF::field() ?><input type="hidden" name="action" value="count"><input type="hidden" name="id" value="<?= $cu['id'] ?>">
        <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Counted drawer cash (₦)</label>
          <input type="number" name="counted_cash" step="0.01" min="0" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm text-right"></div>
        <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Note</label><input name="note" maxlength="500" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"></div>
        <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Record count</button>
      </form>
    <?php else: ?>
      <div class="grid sm:grid-cols-3 gap-3 text-sm mb-3">
        <div><div class="text-xs text-slate-500">Expected</div><div class="font-semibold"><?= money($cu['expected_cash']) ?></div></div>
        <div><div class="text-xs text-slate-500">Counted</div><div class="font-semibold"><?= money($cu['counted_cash']) ?></div></div>
        <div><div class="text-xs text-slate-500">Variance</div><div class="font-bold <?= (int)$cu['variance'] === 0 ? 'text-slate-900' : ((float)$cu['variance'] < 0 ? 'text-red-600' : 'text-amber-600') ?>"><?= (float)$cu['variance'] > 0 ? '+' : '' ?><?= money($cu['variance']) ?></div></div>
      </div>
      <?php if ($cu['status'] === 'counted'): ?>
        <?php if ($needsApproval && !$canApprove): ?>
        <div class="bg-amber-50 border border-amber-200 rounded-lg p-3 text-sm text-amber-800">Variance exceeds the <?= money($threshold) ?> threshold - a manager with approval rights must review this.</div>
        <?php else: ?>
        <form method="POST" class="flex flex-wrap items-end gap-2">
          <?= CSRF::field() ?><input type="hidden" name="action" value="decide"><input type="hidden" name="id" value="<?= $cu['id'] ?>">
          <?php if ($needsApproval): ?><input name="reason" maxlength="500" placeholder="Reason (recommended)" class="flex-1 min-w-[10rem] px-3 py-2 border border-slate-300 rounded-lg text-sm"><?php endif; ?>
          <button type="submit" name="decision" value="approved" class="px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-semibold"><?= $needsApproval ? 'Approve' : 'Finalize' ?></button>
          <?php if ($canApprove): ?><button type="submit" name="decision" value="rejected" class="px-4 py-2 bg-red-100 hover:bg-red-200 text-red-700 rounded-lg text-sm font-semibold">Reject</button><?php endif; ?>
        </form>
        <?php endif; ?>
      <?php endif; ?>
      <?php $apprs = CashUpModel::approvals((int)$cu['id']); if ($apprs): ?>
      <div class="mt-3 pt-3 border-t border-slate-100 text-xs text-slate-500 space-y-1">
        <?php foreach ($apprs as $a): ?>
        <div><span class="font-medium <?= $a['action'] === 'approved' ? 'text-green-700' : 'text-red-600' ?>"><?= ucfirst($a['action']) ?></span> by <?= e($a['actor_name'] ?? 'system') ?> · <?= e(date('d M H:i', strtotime($a['created_at']))) ?><?= $a['reason'] ? ' - ' . e($a['reason']) : '' ?></div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <?php if (!$existing): ?>
  <form method="POST" class="bg-white rounded-xl border border-dashed border-slate-300 p-5 mb-4 flex items-end gap-3">
    <?= CSRF::field() ?><input type="hidden" name="action" value="open">
    <div><label class="block text-xs font-medium text-slate-600 mb-1">Shift label</label><input name="shift" value="default" maxlength="40" class="px-3 py-2 border border-slate-300 rounded-lg text-sm"></div>
    <?= $locSelect ?>
    <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Start cash-up</button>
  </form>
  <?php else: ?>
  <form method="POST" class="mb-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="open">
    <input type="hidden" name="shift" value="shift-<?= count($todays) + 1 ?>">
    <div class="flex items-end gap-3"><?= $locSelect ?>
    <button type="submit" class="text-sm text-indigo-600 hover:underline pb-2">+ Add another shift for <?= e($date) ?></button></div>
  </form>
  <?php endif; ?>

  <!-- History -->
  <h3 class="text-sm font-semibold text-slate-700 mb-2">Recent cash-ups</h3>
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Shift</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Expected</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Counted</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Variance</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$history['data']): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No cash-ups yet.</td></tr>
        <?php else: foreach ($history['data'] as $h): ?>
        <tr>
          <td class="px-4 py-3"><a href="?date=<?= e($h['business_date']) ?>" class="text-indigo-600 hover:underline"><?= e($h['business_date']) ?></a></td>
          <td class="px-4 py-3 text-slate-600"><?= e($h['shift']) ?></td>
          <td class="px-4 py-3 text-right"><?= money($h['expected_cash']) ?></td>
          <td class="px-4 py-3 text-right"><?= $h['status'] === 'open' ? '-' : money($h['counted_cash']) ?></td>
          <td class="px-4 py-3 text-right <?= (int)$h['variance'] === 0 ? 'text-slate-500' : ((float)$h['variance'] < 0 ? 'text-red-600' : 'text-amber-600') ?>"><?= $h['status'] === 'open' ? '-' : ((float)$h['variance'] > 0 ? '+' : '') . money($h['variance']) ?></td>
          <td class="px-4 py-3"><?= cashUpBadge($h['status']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if ($history['pagination']['totalPages'] > 1): ?>
    <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($history['pagination'], BASE_URL . '/cash_up.php?x=1') ?></div>
    <?php endif; ?>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Cash-up', 'content' => ob_get_clean()]);
