<?php
/**
 * Batches & expiry (FR-BATCH-01/02). Enterprise-tier; requires 'inventory.manage'.
 * Lists batches, flags near-expiry stock, and lets you register an opening/adjustment batch for a
 * batch-tracked product (which adds stock via a typed adjustment so on-hand stays consistent).
 * Batches are normally born from goods receipts (Purchasing); this is the manual entry point.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('batches')) { Flash::error('Batch tracking is an Enterprise feature.'); redirect('index.php'); }
Permission::require('inventory.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_batch') {
    CSRF::require();
    $pid   = (int)($_POST['product_id'] ?? 0);
    $code  = Sanitize::string($_POST['code'] ?? '', 80);
    $exp   = Sanitize::date($_POST['expiry_date'] ?? '') ?: null;
    $qty   = Sanitize::decimal($_POST['quantity'] ?? 0);
    $cost  = Sanitize::decimal($_POST['unit_cost'] ?? 0);
    $product = ProductModel::find($pid);

    if (!$product) {
        Flash::error('Product not found.');
    } elseif (!BatchModel::isTracked($pid)) {
        Flash::error('That product is not batch-tracked. Enable it on the Units & Barcodes page first.');
    } elseif ($code === '' || $qty <= 0) {
        Flash::error('A batch code and a positive quantity are required.');
    } else {
        Database::beginTransaction();
        try {
            $batchId = BatchModel::addBatch($pid, $code, $exp, $qty, $cost);
            // Keep on-hand == Σ(batches): the opening batch adds real stock via a typed movement.
            InventoryModel::postMovement($pid, $qty, 'adjustment', $batchId, "Opening batch {$code}", Tenant::id());
            Database::commit();
            Flash::success('Batch added.');
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Add batch failed: ' . $e->getMessage());
            Flash::error('Could not add the batch.');
        }
    }
    redirect('batches.php');
}

$expiring   = BatchModel::expiring(30);
$result     = BatchModel::all(max(1, (int)($_GET['page'] ?? 1)));
$tracked    = array_filter(ProductModel::allActive(), fn($p) => (int)($p['is_batch_tracked'] ?? 0) === 1);

ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ addOpen:false }">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Batches &amp; expiry</h1><p class="text-sm text-slate-500">Batch-tracked stock, consumed first-expiry-first-out.</p></div>
    <?php if ($tracked): ?><button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ Opening batch</button><?php endif; ?>
  </div>

  <?php if ($expiring): ?>
  <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 mb-4">
    <div class="flex items-center gap-2 text-amber-800 font-semibold text-sm mb-2">
      <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126z"/></svg>
      <?= count($expiring) ?> batch<?= count($expiring) === 1 ? '' : 'es' ?> at or near expiry
    </div>
    <ul class="text-sm text-amber-900 space-y-1">
      <?php foreach ($expiring as $b): $d = (int)$b['days_left']; ?>
      <li>· <strong><?= e($b['product_name']) ?></strong> — batch <?= e($b['code']) ?>, <?= number_format((float)$b['quantity_remaining'], 2) ?> <?= e($b['unit']) ?>,
        <?= $d < 0 ? '<span class="text-red-700 font-medium">expired ' . abs($d) . 'd ago</span>' : ($d === 0 ? '<span class="text-red-700 font-medium">expires today</span>' : 'expires in ' . $d . 'd') ?>
        (<?= e($b['expiry_date']) ?>)</li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <?php if ($tracked): ?>
  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-5 gap-3 items-end">
      <?= CSRF::field() ?><input type="hidden" name="action" value="add_batch">
      <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Product</label>
        <select name="product_id" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
          <option value="">Choose…</option>
          <?php foreach ($tracked as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
        </select></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Batch code</label><input name="code" required maxlength="80" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Expiry</label><input type="date" name="expiry_date" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Quantity</label><input type="number" name="quantity" step="0.01" min="0.01" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Unit cost</label><input type="number" name="unit_cost" step="0.01" min="0" value="0" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Add batch</button>
      <p class="sm:col-span-5 text-xs text-slate-400">Adds stock to this product (a typed adjustment). For received goods, use Purchasing instead.</p>
    </form>
  </div>
  <?php else: ?>
  <div class="bg-slate-50 border border-slate-200 rounded-xl p-4 text-sm text-slate-600 mb-4">No products are batch-tracked yet. Turn on batch tracking for a product on the <a href="<?= BASE_URL ?>/product_units.php" class="text-indigo-600 underline">Units &amp; Barcodes</a> page.</div>
  <?php endif; ?>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Batch</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Expiry</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Remaining</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Received</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$result['data']): ?>
        <tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">No batches yet.</td></tr>
        <?php else: foreach ($result['data'] as $b): $d = $b['expiry_date'] !== null ? (int)$b['days_left'] : null; ?>
        <tr class="<?= (float)$b['quantity_remaining'] <= 0 ? 'opacity-50' : '' ?>">
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($b['product_name']) ?></td>
          <td class="px-4 py-3 font-mono text-slate-600"><?= e($b['code']) ?></td>
          <td class="px-4 py-3">
            <?php if ($b['expiry_date'] === null): ?><span class="text-slate-400">—</span>
            <?php elseif ($d < 0): ?><span class="text-red-700 font-medium"><?= e($b['expiry_date']) ?> (expired)</span>
            <?php elseif ($d <= 30): ?><span class="text-amber-700"><?= e($b['expiry_date']) ?> (<?= $d ?>d)</span>
            <?php else: ?><span class="text-slate-600"><?= e($b['expiry_date']) ?></span><?php endif; ?>
          </td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format((float)$b['quantity_remaining'], 2) ?> <span class="text-xs text-slate-400"><?= e($b['unit']) ?></span></td>
          <td class="px-4 py-3 text-right font-mono text-slate-500"><?= number_format((float)$b['quantity_received'], 2) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if ($result['pagination']['totalPages'] > 1): ?>
    <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($result['pagination'], BASE_URL . '/batches.php?x=1') ?></div>
    <?php endif; ?>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Batches', 'content' => ob_get_clean()]);
