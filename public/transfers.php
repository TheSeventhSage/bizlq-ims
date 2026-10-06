<?php
/** Stock transfers between locations (FR-LOC-03). Enterprise-tier; requires 'locations.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Transfers are an Enterprise feature.'); redirect('index.php'); }
Permission::require('locations.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $act = $_POST['action'] ?? 'send';
    if ($act === 'receive' || $act === 'cancel') {
        [$ok, $e] = $act === 'receive'
            ? TransferModel::receive((int)($_POST['id'] ?? 0))
            : TransferModel::cancel((int)($_POST['id'] ?? 0));
        $ok ? Flash::success($act === 'receive' ? 'Stock received.' : 'Transfer cancelled - stock is back at the source.') : Flash::error($e);
        redirect('transfers.php');
    }
    $args = [
        (int)($_POST['product_id'] ?? 0),
        (int)($_POST['from_location_id'] ?? 0),
        (int)($_POST['to_location_id'] ?? 0),
        (float)($_POST['quantity'] ?? 0),
        Sanitize::string($_POST['note'] ?? '', 255),
    ];
    // "Move at once" skips the in-transit step, for two places that are really one.
    $instant = !empty($_POST['instant']);
    [$ok, $e] = $instant ? TransferModel::transfer(...$args) : TransferModel::dispatch(...$args);
    $ok ? Flash::success($instant ? 'Stock transferred.' : 'Sent. It stays in transit until it is received.') : Flash::error($e);
    redirect('transfers.php');
}

$locations = LocationModel::all(null, true);
$fromLocations = Permission::filterLocations($locations);   // a restricted user sends only from their own locations
$products  = ProductModel::allActive();
$result    = TransferModel::all(max(1, (int)($_GET['page'] ?? 1)));

ob_start(); ?>
<div class="max-w-4xl mx-auto" x-data="{ open: <?= count($locations) > 1 ? 'true' : 'false' ?> }">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Transfers</h1><p class="text-sm text-slate-500">Move stock between your locations.</p></div>
    <button @click="open=!open" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">New transfer</button>
  </div>

  <?php if (count($locations) < 2): ?>
  <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm text-amber-800">Add another <a href="<?= BASE_URL ?>/locations.php" class="font-medium underline">location</a> before you can transfer stock.</div>
  <?php else: ?>
  <div x-show="open" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-5 gap-3 items-end">
      <?= CSRF::field() ?>
      <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Product</label>
        <select name="product_id" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
          <option value="">Choose…</option>
          <?php foreach ($products as $p): ?><option value="<?= $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
        </select></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">From</label>
        <select name="from_location_id" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
          <?php foreach ($fromLocations as $l): ?><option value="<?= $l['id'] ?>"><?= e($l['name']) ?></option><?php endforeach; ?>
        </select></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">To</label>
        <select name="to_location_id" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
          <?php foreach ($locations as $i => $l): ?><option value="<?= $l['id'] ?>" <?= $i === 1 ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
        </select></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Qty</label>
        <input type="number" name="quantity" step="0.01" min="0.01" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
      <div class="sm:col-span-3"><input name="note" maxlength="255" placeholder="Note (optional)" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <label class="text-xs text-slate-600 flex items-center gap-2"><input type="checkbox" name="instant" value="1" class="rounded border-slate-300"> Move at once (skip transit)</label>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Send</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">From → To</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Qty</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Note</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$result['data']): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No transfers yet.</td></tr>
        <?php else: foreach ($result['data'] as $t): ?>
        <tr>
          <td class="px-4 py-3 text-slate-500"><?= e(date('d M Y', strtotime($t['created_at']))) ?></td>
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($t['product_name']) ?></td>
          <td class="px-4 py-3 text-slate-700"><?= e($t['from_name']) ?> <span class="text-slate-400">→</span> <?= e($t['to_name']) ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format($t['quantity'], 2) ?> <span class="text-xs text-slate-400"><?= e($t['unit']) ?></span></td>
          <td class="px-4 py-3">
            <?php if ($t['status'] === 'in_transit'): ?>
              <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium bg-amber-100 text-amber-700">In transit</span>
              <form method="POST" class="inline-flex gap-2 ml-2">
                <?= CSRF::field() ?><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
                <button name="action" value="receive" class="text-xs font-semibold text-green-700 hover:underline">Receive</button>
                <button name="action" value="cancel" class="text-xs font-semibold text-red-600 hover:underline" data-confirm="Cancel this transfer and return the stock to <?= e($t['from_name']) ?>?">Cancel</button>
              </form>
            <?php elseif ($t['status'] === 'cancelled'): ?>
              <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium bg-slate-100 text-slate-600">Cancelled</span>
            <?php else: ?>
              <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium bg-green-100 text-green-700">Received</span>
            <?php endif; ?>
          </td>
          <td class="px-4 py-3 text-slate-500"><?= e($t['note'] ?? '') ?: '-' ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?= paginationHtml($result['pagination'], BASE_URL . '/transfers.php?x=1') ?>
</div>
<?php
renderView('', ['pageTitle' => 'Transfers', 'content' => ob_get_clean()]);
