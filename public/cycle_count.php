<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// FR-RECON-09: cycle counts can be recorded any time - they do NOT require an open
// business day, because the perpetual ledger (not a daily full count) is the source of
// truth. Counting a subset and posting the deltas is the standard drift-correction path.
// FR-LOC: an Enterprise tenant with several locations counts one location at a time.
$countLocs = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
$restricted = Permission::allowedLocationIds() !== null;       // a restricted user counts one of their own locations
$countLoc  = null;
$wantLoc   = (int)($_POST['location_id'] ?? $_GET['location'] ?? 0);
if ($wantLoc && isset(array_column($countLocs, 'name', 'id')[$wantLoc]) && (count($countLocs) > 1 || $restricted)) $countLoc = $wantLoc;
if ($restricted && $countLoc === null && $countLocs) $countLoc = (int)$countLocs[0]['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $counts = [];
    foreach ($_POST['counted'] ?? [] as $pid => $val) {
        if ($val === '' || $val === null) continue; // only products the operator actually counted
        $counts[] = [
            'product_id' => (int)$pid,
            'counted'    => Sanitize::decimal($val),
            'note'       => Sanitize::string($_POST['note'][$pid] ?? '', 500),
        ];
    }
    if (empty($counts)) {
        Flash::error('Enter a counted quantity for at least one product.');
        redirect('cycle_count.php' . ($countLoc ? '?location=' . $countLoc : ''));
    }
    try {
        $n = CycleCountModel::record($counts, null, $countLoc);
        $n > 0
            ? Flash::success("Cycle count recorded - {$n} product" . ($n === 1 ? '' : 's') . " adjusted.")
            : Flash::success('Cycle count recorded - all counted products already matched.');
    } catch (Throwable $e) {
        Flash::error('Cycle count failed. Please try again.');
    }
    redirect('cycle_count.php' . ($countLoc ? '?location=' . $countLoc : ''));
}

$products = CycleCountModel::products(null, $countLoc);

ob_start(); ?>
<?php if (count($countLocs) > 1 || $restricted): ?>
<form method="GET" class="flex items-end gap-2 mb-4">
  <div><label class="block text-xs font-medium text-slate-600 mb-1">Count which location?</label>
    <select name="location" data-autosubmit class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
      <?php if (!$restricted): ?><option value="">The whole business (difference goes to Main)</option><?php endif; ?>
      <?php foreach ($countLocs as $l): ?><option value="<?= (int)$l['id'] ?>" <?= $countLoc === (int)$l['id'] ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
    </select></div>
</form>
<?php endif; ?>
<div class="flex flex-wrap gap-3 items-center mb-5">
  <span class="text-sm text-slate-500">
    Count any subset of products and record the result. On-hand is corrected by the difference -
    no need to close the day.
  </span>
</div>

<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6">
  <?php if (empty($products)): ?>
  <p class="text-slate-400 text-sm py-6 text-center">No active products found.</p>
  <?php else: ?>
  <form method="POST">
    <?= CSRF::field() ?>
    <?php if ($countLoc): ?><input type="hidden" name="location_id" value="<?= $countLoc ?>"><?php endif; ?>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Unit</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">On Hand</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Counted</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Difference</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Note</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($products as $p): ?>
          <tr data-pid="<?= $p['product_id'] ?>" data-onhand="<?= $p['current_quantity'] ?>">
            <td class="px-4 py-3 font-medium text-slate-900"><?= e($p['name']) ?></td>
            <td class="px-4 py-3 text-slate-500"><?= e($p['unit']) ?></td>
            <td class="px-4 py-3 text-right font-mono"><?= number_format($p['current_quantity'], 2) ?></td>
            <td class="px-4 py-3 text-right">
              <input type="number" name="counted[<?= $p['product_id'] ?>]" step="0.01" min="0"
                     placeholder="-"
                     class="cc-input w-28 px-2 py-1 border border-slate-300 rounded text-sm text-right"
                     data-onhand="<?= $p['current_quantity'] ?>">
            </td>
            <td class="px-4 py-3 text-right font-mono cc-diff text-slate-400">-</td>
            <td class="px-4 py-3">
              <input type="text" name="note[<?= $p['product_id'] ?>]" maxlength="500"
                     placeholder="Optional"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="pt-4 border-t border-slate-100 flex gap-3">
      <button type="submit" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg text-sm">
        Record Cycle Count
      </button>
    </div>
  </form>
  <?php endif; ?>
</div>

<script nonce="<?= csp_nonce() ?>">
document.querySelectorAll('.cc-input').forEach(input => {
  const handle = () => {
    const onhand = parseFloat(input.dataset.onhand) || 0;
    const cell   = input.closest('tr').querySelector('.cc-diff');
    if (input.value === '') { cell.textContent = '-'; cell.className = 'px-4 py-3 text-right font-mono cc-diff text-slate-400'; return; }
    const diff = (parseFloat(input.value) || 0) - onhand;
    cell.textContent = (diff > 0 ? '+' : '') + diff.toFixed(2);
    cell.className = 'px-4 py-3 text-right font-mono cc-diff ' +
      (diff > 0 ? 'text-green-600' : diff < 0 ? 'text-red-600' : 'text-slate-500');
  };
  input.addEventListener('input', handle);
});
</script>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Cycle Count', 'content' => $content]);
