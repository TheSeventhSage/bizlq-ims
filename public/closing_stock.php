<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$gate = isset($_GET['gate']);
if (($gate || $_SERVER['REQUEST_METHOD'] === 'POST') && Ims\Modules\Day\Day::automatic(Tenant::id())) {
    Flash::success('Days now open and close by themselves at midnight. Count your stock here any time.');
    redirect('cycle_count.php');
}

// ─── DATA ENTRY (POST) ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $date = Sanitize::date($_POST['record_date'] ?? '') ?? date('Y-m-d');
    if (($_POST['action'] ?? '') === 'reopen') {
        try { Ims\Modules\Day\Day::reopen(Tenant::id(), $date); AuditModel::log('day.reopen', 'business_day', null, ['status' => 'closed'], ['date' => $date, 'status' => 'open']); Flash::success('The day is open again. This was recorded.'); redirect('index.php'); }
        catch (RuntimeException $e) { Flash::error($e->getMessage()); redirect('index.php'); }
    }
    $counts = []; $notes = []; $reasons = [];
    foreach ($_POST['physical_qty'] ?? [] as $pid => $qty) {
        $pid = (int)$pid;
        $counts[$pid] = is_string($qty) ? $qty : '';
        $reason = Sanitize::string($_POST['reason'][$pid] ?? '', 100);
        $note = Sanitize::string($_POST['notes'][$pid] ?? '');
        $notes[$pid] = $note;
        $reasons[$pid] = ['reason' => $reason, 'note' => Sanitize::string($_POST['custom_note'][$pid] ?? '')];
    }
    try {
        $r = Ims\Modules\Day\Day::close(Tenant::id(), $date, $counts, $notes, $reasons);
        AuditModel::log('day.close', 'business_day', null, null, ['date' => $date] + $r);
        Flash::success('Business day closed. ' . $r['counted'] . ' counted, ' . $r['not_counted'] . ' not counted.');
        redirect('index.php');
    } catch (RuntimeException $e) {
        Flash::error($e->getMessage());
        redirect('closing_stock.php?gate=1&date=' . $date);
    } catch (Exception $e) {
        Logger::error('Close day failed: ' . $e->getMessage());
        Flash::error('Failed to close the business day.');
        redirect('closing_stock.php?gate=1&date=' . $date);
    }
}

// ─── HISTORY VIEW ───────────────────────────────────────────────────────────────
// Without ?gate=1 this page is a read-only history view (reached from the sidebar).
if (!$gate) {
    $date = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
    if ($date > date('Y-m-d')) $date = date('Y-m-d');
    $products = ClosingStockModel::getForDate($date);
    $canClose = BusinessDayModel::isOpenOn($date) && ReconPolicy::isManual();

    ob_start(); ?>
    <div class="flex flex-wrap gap-3 items-center mb-5">
      <form class="flex gap-2 items-center" method="GET">
        <label class="text-sm font-medium text-slate-700">Date:</label>
        <input type="date" name="date" value="<?= $date ?>" max="<?= date('Y-m-d') ?>"
               class="px-3 py-2 border border-slate-300 rounded-lg text-sm" data-autosubmit>
      </form>
      <span class="text-sm text-slate-500">Closing stock history for <strong><?= date('D, d M Y', strtotime($date)) ?></strong></span>
      <?php if ($canClose): ?>
      <a href="<?= BASE_URL ?>/closing_stock.php?gate=1&date=<?= $date ?>"
         class="ml-auto px-4 py-2 bg-slate-700 hover:bg-slate-800 text-white text-sm font-medium rounded-lg">
        Close This Day
      </a>
      <?php else: ?>
      <span class="ml-auto text-xs text-slate-400">Read-only · close the day from the dashboard to record stock</span>
      <?php endif; ?>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6">
      <?php if (empty($products)): ?>
      <p class="text-slate-400 text-sm py-6 text-center">No active products found.</p>
      <?php else: ?>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200">
            <tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Opening</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Sold</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Expected</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Physical</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Variance</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($products as $p):
              $variance = $p['variance'] ?? ($p['physical_quantity'] !== null ? $p['physical_quantity'] - $p['expected_qty'] : null);
            ?>
            <tr>
              <td class="px-4 py-3 font-medium text-slate-900"><?= e($p['name']) ?> <span class="text-slate-400 text-xs"><?= e($p['unit']) ?></span></td>
              <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($p['opening_qty']) ?></td>
              <td class="px-4 py-3 text-right font-mono text-red-600"><?= fmt_qty($p['sold_qty']) ?></td>
              <td class="px-4 py-3 text-right font-mono font-medium"><?= fmt_qty($p['expected_qty']) ?></td>
              <td class="px-4 py-3 text-right font-mono"><?= $p['physical_quantity'] !== null ? fmt_qty($p['physical_quantity']) : '-' ?></td>
              <td class="px-4 py-3 text-right font-mono <?= $variance === null ? '' : ($variance > 0 ? 'text-green-600' : ($variance < 0 ? 'text-red-600' : 'text-slate-500')) ?>">
                <?= $variance !== null ? ($variance > 0 ? '+' : '') . fmt_qty($variance) : '-' ?>
              </td>
              <td class="px-4 py-3 text-slate-600">
                <?= e($p['notes'] ?? '') ?: '<span class="text-slate-300">-</span>' ?>
                <?php if (!empty($p['edit_reason'])): ?>
                <div class="mt-1.5">
                  <span class="inline-block px-2 py-0.5 rounded text-xs font-semibold bg-amber-100 text-amber-800 border border-amber-200">
                    <?= e($p['edit_reason']) ?>
                  </span>
                  <?php if (!empty($p['edit_note'])): ?>
                  <p class="mt-1 text-xs text-slate-500"><?= e($p['edit_note']) ?></p>
                  <?php endif; ?>
                </div>
                <?php endif; ?>
              </td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Closing Stock', 'content' => $content]);
    exit;
}

// ─── GATED DATA ENTRY VIEW ──────────────────────────────────────────────────────
// Closing data entry requires an open business day - today by default, but the
// tenant may also target a specific past day left open (FR-RECON-06 remediation).
$date = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
if ($date > date('Y-m-d')) $date = date('Y-m-d');
if (!BusinessDayModel::isOpenOn($date)) {
    if (BusinessDayModel::isClosedOn($date) && Permission::can('day.reopen')) {
        ob_start(); ?>
<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6 max-w-lg">
  <p class="text-sm text-slate-700">The day for <strong><?= e(date('D, d M Y', strtotime($date))) ?></strong> is closed.</p>
  <form method="POST" class="mt-4" data-confirm="Reopen this day? This is recorded, and only allowed while no later day exists.">
    <?= CSRF::field() ?><input type="hidden" name="action" value="reopen"><input type="hidden" name="record_date" value="<?= e($date) ?>">
    <button type="submit" class="px-4 py-2 bg-amber-600 text-white rounded-lg text-sm font-semibold">Reopen the day</button>
  </form>
</div>
<?php   renderView('', ['pageTitle' => 'Closing Stock', 'content' => ob_get_clean()]);
        exit;
    }
    Flash::error('No open business day for that date to close. Open the day from the dashboard first.');
    redirect('index.php');
}

$products = ClosingStockModel::getForDate($date);
$reasons  = ['Unrecorded Sale', 'Spoilage / Damage', 'Internal Use', 'Counting Error'];
ob_start(); ?>

<div class="flex flex-wrap gap-3 items-center mb-5">
  <span class="text-sm text-slate-500">Closing the business day for <strong><?= date('D, d M Y', strtotime($date)) ?></strong></span>
</div>

<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6" x-data="closeConfirm">
  <form method="POST" x-ref="closeForm">
    <?= CSRF::field() ?>
    <input type="hidden" name="record_date" value="<?= $date ?>">
    <?php if (empty($products)): ?>
    <p class="text-slate-400 text-sm py-6 text-center">No active products found.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Opening</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Sold</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Expected</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Physical count (optional)</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Variance</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100" id="closing-tbody">
          <?php foreach ($products as $p):
            $variance = $p['variance'] ?? ($p['physical_quantity'] !== null ? $p['physical_quantity'] - $p['expected_qty'] : null);
            $prefill  = $p['physical_quantity'] !== null ? fmt_qty($p['physical_quantity'], false) : '';
          ?>
          <tr data-pid="<?= $p['product_id'] ?>" data-expected="<?= $p['expected_qty'] ?>">
            <td class="px-4 py-3 font-medium text-slate-900"><?= e($p['name']) ?> <span class="text-slate-400 text-xs"><?= e($p['unit']) ?></span></td>
            <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($p['opening_qty']) ?></td>
            <td class="px-4 py-3 text-right font-mono text-red-600"><?= fmt_qty($p['sold_qty']) ?></td>
            <td class="px-4 py-3 text-right font-mono font-medium"><?= fmt_qty($p['expected_qty']) ?></td>
            <td class="px-4 py-3 text-right">
              <input type="hidden" name="expected_qty[<?= $p['product_id'] ?>]" value="<?= $p['expected_qty'] ?>">
              <input type="number" name="physical_qty[<?= $p['product_id'] ?>]" step="0.0001" min="0" placeholder="Not counted"
                     value="<?= $prefill ?>"
                     class="variance-input w-28 px-2 py-1 border border-slate-300 rounded text-sm text-right"
                     data-expected="<?= $p['expected_qty'] ?>">
            </td>
            <td class="px-4 py-3 text-right font-mono variance-display
              <?= $variance === null ? '' : ($variance > 0 ? 'text-green-600' : ($variance < 0 ? 'text-red-600' : 'text-slate-500')) ?>">
              <?= $variance !== null ? ($variance > 0 ? '+' : '') . fmt_qty($variance) : '-' ?>
            </td>
            <td class="px-4 py-3">
              <input type="text" name="notes[<?= $p['product_id'] ?>]" maxlength="500"
                     placeholder="Explain variance"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </td>
          </tr>
          <tr class="reason-row hidden bg-amber-50" data-reason-for="<?= $p['product_id'] ?>">
            <td colspan="7" class="px-4 py-3">
              <div class="flex flex-wrap gap-3 items-start">
                <div>
                  <label class="block text-xs font-medium text-amber-800 mb-1">Reason for variance *</label>
                  <select name="reason[<?= $p['product_id'] ?>]"
                          class="reason-select px-2 py-1 border border-amber-300 rounded text-sm bg-white">
                    <?php foreach ($reasons as $r): ?>
                    <option value="<?= e($r) ?>"><?= e($r) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="flex-1 min-w-[14rem]">
                  <label class="block text-xs font-medium text-amber-800 mb-1">Explanation *</label>
                  <textarea name="custom_note[<?= $p['product_id'] ?>]" rows="1" maxlength="500"
                            placeholder="Describe why the physical count differs from expected"
                            class="reason-note w-full px-2 py-1 border border-amber-300 rounded text-sm"></textarea>
                </div>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="pt-4 border-t border-slate-100 flex gap-3">
      <button type="button" @click="askClose()"
              class="px-5 py-2 bg-slate-700 hover:bg-slate-800 text-white font-medium rounded-lg text-sm">
        Close Business Day
      </button>
      <a href="<?= BASE_URL ?>/index.php" class="px-5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium rounded-lg text-sm">
        Cancel
      </a>
    </div>
    <?php endif; ?>
  </form>

  <!-- Close-day confirmation: closing is final for the day (no reopen till the next day). -->
  <div x-show="confirmClose" x-cloak class="fixed inset-0 z-[70] flex items-center justify-center p-4" style="display:none">
    <div class="absolute inset-0 bg-slate-900/50" @click="confirmClose=false"
         x-show="confirmClose"
         x-transition:enter="ease-out duration-200" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
         x-transition:leave="ease-in duration-150"  x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"></div>

    <div class="relative bg-white rounded-2xl shadow-2xl max-w-md w-full p-6"
         @keydown.escape.window="confirmClose=false"
         x-show="confirmClose"
         x-transition:enter="ease-out duration-200" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100"
         x-transition:leave="ease-in duration-150"  x-transition:leave-start="opacity-100 scale-100" x-transition:leave-end="opacity-0 scale-95">
      <div class="flex items-start gap-4">
        <div class="flex-shrink-0 w-11 h-11 rounded-full bg-amber-100 text-amber-600 flex items-center justify-center">
          <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z"/>
          </svg>
        </div>
        <div class="min-w-0">
          <h3 class="text-base font-semibold text-slate-900">Close this business day?</h3>
          <p class="text-sm text-slate-500 mt-1">Please confirm - this action has consequences:</p>
          <ul class="mt-3 space-y-2 text-sm text-slate-600">
            <li class="flex gap-2">
              <span class="text-amber-500 mt-0.5">•</span>
              <span>Your physical counts are committed and any <strong>variance adjustments are posted to the stock ledger</strong>.</span>
            </li>
            <li class="flex gap-2">
              <span class="text-amber-500 mt-0.5">•</span>
              <span>Once closed, <strong>today's day is final - it can't be reopened</strong>. Sales stay locked until you open a <strong>new day</strong> (next calendar day).</span>
            </li>
          </ul>
        </div>
      </div>
      <div class="mt-6 flex gap-3 justify-end">
        <button type="button" @click="confirmClose=false"
                class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium rounded-lg text-sm">
          Cancel
        </button>
        <button type="button" @click="submitClose()"
                class="px-4 py-2 bg-slate-800 hover:bg-slate-900 text-white font-medium rounded-lg text-sm">
          Yes, close the day
        </button>
      </div>
    </div>
  </div>
</div>

<script nonce="<?= csp_nonce() ?>">
// Live variance calculation + reveal reason/note when physical differs from expected.
document.querySelectorAll('.variance-input').forEach(input => {
  const handle = () => {
    const expected = parseFloat(input.dataset.expected) || 0;
    const physical = parseFloat(input.value) || 0;
    const variance = physical - expected;
    const row  = input.closest('tr');
    const cell = row.querySelector('.variance-display');
    cell.textContent = (variance > 0 ? '+' : '') + variance.toFixed(2);
    cell.className = 'px-4 py-3 text-right font-mono variance-display ' +
      (variance > 0 ? 'text-green-600' : variance < 0 ? 'text-red-600' : 'text-slate-500');

    const reasonRow = row.nextElementSibling;
    if (reasonRow && reasonRow.classList.contains('reason-row')) {
      const note = reasonRow.querySelector('.reason-note');
      const differs = Math.abs(variance) > 0.0001 && input.value !== '';
      if (differs) {
        reasonRow.classList.remove('hidden');
        note.required = true;
      } else {
        reasonRow.classList.add('hidden');
        note.required = false;
      }
    }
  };
  input.addEventListener('input', handle);
  input.addEventListener('change', handle);
});
</script>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Close Business Day', 'content' => $content]);
