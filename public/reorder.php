<?php
/** Reorder suggestions + auto-draft POs (FR-ANALYTICS-01/02). Enterprise; 'purchasing.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('purchasing')) { Flash::error('Reorder planning is an Enterprise feature.'); redirect('index.php'); }
Permission::require('purchasing.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'autodraft') {
    CSRF::require();
    [$created, $skipped] = ReorderModel::autoDraft();
    if ($created > 0) {
        $msg = "Drafted {$created} purchase order" . ($created === 1 ? '' : 's') . '.';
        if ($skipped) $msg .= " {$skipped} product(s) skipped — no known supplier.";
        Flash::success($msg);
        redirect('purchase_orders.php');
    } else {
        Flash::error($skipped ? "Nothing drafted — {$skipped} suggested product(s) have no supplier on any past PO." : 'Nothing to reorder right now.');
    }
    redirect('reorder.php');
}

$suggestions = ReorderModel::suggestions();
$draftable   = count(array_filter($suggestions, fn($s) => $s['supplier_id'] !== null));

ob_start(); ?>
<div class="max-w-5xl mx-auto">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Reorder planning</h1><p class="text-sm text-slate-500">Suggestions from reorder levels and 30-day sales velocity.</p></div>
    <?php if ($draftable > 0): ?>
    <form method="POST" onsubmit="return confirm('Draft purchase orders for <?= $draftable ?> product(s), grouped by supplier?');">
      <?= CSRF::field() ?><input type="hidden" name="action" value="autodraft">
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Auto-draft POs (<?= $draftable ?>)</button>
    </form>
    <?php endif; ?>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">On hand</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Reorder at</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Avg/day</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Why</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Suggested</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Supplier</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$suggestions): ?>
        <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">Nothing needs reordering. 🎉</td></tr>
        <?php else: foreach ($suggestions as $s): ?>
        <tr>
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($s['name']) ?></td>
          <td class="px-4 py-3 text-right font-mono <?= $s['current_qty'] <= 0 ? 'text-red-600 font-bold' : '' ?>"><?= number_format($s['current_qty'], 2) ?></td>
          <td class="px-4 py-3 text-right font-mono text-slate-500"><?= number_format($s['reorder_level'], 2) ?></td>
          <td class="px-4 py-3 text-right font-mono text-slate-500"><?= number_format($s['avg_daily'], 2) ?></td>
          <td class="px-4 py-3 text-xs"><span class="<?= str_starts_with($s['reason'], 'At/below') ? 'text-red-600' : 'text-amber-600' ?>"><?= e($s['reason']) ?></span></td>
          <td class="px-4 py-3 text-right font-mono font-semibold text-indigo-700"><?= number_format($s['suggested_qty'], 2) ?> <span class="text-xs text-slate-400"><?= e($s['unit']) ?></span></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['supplier_name'] ? e($s['supplier_name']) : '<span class="text-amber-600 text-xs">none — set on a PO</span>' ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <p class="text-xs text-slate-400 mt-3">Auto-draft groups suggested lines by each product's most-recent supplier into draft POs you can review and send.</p>
</div>
<?php
renderView('', ['pageTitle' => 'Reorder Planning', 'content' => ob_get_clean()]);
