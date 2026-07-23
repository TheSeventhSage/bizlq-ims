<?php
/**
 * Units, SKU & barcodes per product (FR-UOM-01, FR-SKU-01, FR-BATCH-01 toggle).
 * Enterprise-tier; requires 'products.manage'. Kept separate from products.php so the shared
 * SMB catalogue path is untouched (INV-1).
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Units & barcodes are an Enterprise feature.'); redirect('index.php'); }
Permission::require('products.manage');

$pid = (int)($_GET['product'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $pid    = (int)($_POST['product_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $product = ProductModel::find($pid);
    if (!$product) { Flash::error('Product not found.'); redirect('product_units.php'); }

    if ($action === 'save_identity') {
        [$ok, $e] = BarcodeModel::setSku($pid, Sanitize::string($_POST['sku'] ?? '', 64));
        if ($ok && Tier::feature('batches')) {
            Database::query('UPDATE products SET is_batch_tracked = ? WHERE id = ? AND tenant_id = ?',
                [isset($_POST['is_batch_tracked']) ? 1 : 0, $pid, Tenant::id()]);
        }
        $ok ? Flash::success('Product identity saved.') : Flash::error($e);
    } elseif ($action === 'add_uom') {
        [$ok, $e] = UomModel::create($pid, Sanitize::string($_POST['name'] ?? '', 50), Sanitize::decimal($_POST['factor'] ?? 0));
        $ok ? Flash::success('Unit added.') : Flash::error($e);
    } elseif ($action === 'del_uom') {
        [$ok, $e] = UomModel::delete((int)($_POST['uom_id'] ?? 0));
        $ok ? Flash::success('Unit removed.') : Flash::error($e);
    } elseif ($action === 'add_barcode') {
        [$ok, $e] = BarcodeModel::create($pid, Sanitize::string($_POST['barcode'] ?? '', 64), ((int)($_POST['uom_id'] ?? 0)) ?: null);
        $ok ? Flash::success('Barcode added.') : Flash::error($e);
    } elseif ($action === 'del_barcode') {
        BarcodeModel::delete((int)($_POST['barcode_id'] ?? 0));
        Flash::success('Barcode removed.');
    }
    redirect('product_units.php?product=' . $pid);
}

$products = ProductModel::allActive();
$product  = $pid ? ProductModel::find($pid) : null;
$uoms     = $product ? UomModel::forProduct($pid) : [];
$barcodes = $product ? BarcodeModel::forProduct($pid) : [];
$batchOn  = Tier::feature('batches');

ob_start(); ?>
<div class="max-w-4xl mx-auto">
  <div class="mb-5">
    <h1 class="text-lg font-semibold text-slate-900">Units &amp; Barcodes</h1>
    <p class="text-sm text-slate-500">Define pack sizes, SKUs and scannable barcodes per product.</p>
  </div>

  <form method="GET" class="mb-5">
    <label class="block text-xs font-medium text-slate-600 mb-1">Product</label>
    <select name="product" onchange="this.form.submit()" class="w-full max-w-md px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
      <option value="">Choose a product…</option>
      <?php foreach ($products as $p): ?>
      <option value="<?= $p['id'] ?>" <?= $p['id'] == $pid ? 'selected' : '' ?>><?= e($p['name']) ?> (<?= e($p['unit']) ?>)</option>
      <?php endforeach; ?>
    </select>
  </form>

  <?php if (!$product): ?>
  <div class="bg-white rounded-xl border border-slate-200 p-10 text-center text-slate-400">Select a product to manage its units and barcodes.</div>
  <?php else: ?>

  <!-- Identity: SKU + batch tracking -->
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <h3 class="text-sm font-semibold text-slate-700 mb-3">Identity</h3>
    <form method="POST" class="flex flex-wrap items-end gap-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="save_identity"><input type="hidden" name="product_id" value="<?= $pid ?>">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">SKU</label>
        <input name="sku" value="<?= e($product['sku'] ?? '') ?>" maxlength="64" placeholder="e.g. COKE-50CL" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
      </div>
      <?php if ($batchOn): ?>
      <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-2">
        <input type="checkbox" name="is_batch_tracked" value="1" <?= (int)($product['is_batch_tracked'] ?? 0) ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600">
        Track batches &amp; expiry
      </label>
      <?php endif; ?>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save</button>
    </form>
    <p class="text-xs text-slate-400 mt-2">Base unit is <strong><?= e($product['unit']) ?></strong> - all stock is counted in this unit.</p>
  </div>

  <!-- Alternate units -->
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <h3 class="text-sm font-semibold text-slate-700 mb-1">Alternate units</h3>
    <p class="text-xs text-slate-500 mb-3">A pack size expressed in base units. E.g. 1 Carton = 12 <?= e($product['unit']) ?>.</p>
    <table class="w-full text-sm mb-3">
      <thead><tr class="text-left text-slate-500 border-b border-slate-100">
        <th class="py-2">Unit</th><th class="py-2">1 unit =</th><th></th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <tr><td class="py-2 font-medium"><?= e($product['unit']) ?> <span class="text-xs text-slate-400">(base)</span></td><td class="py-2 text-slate-500">1 <?= e($product['unit']) ?></td><td></td></tr>
        <?php foreach ($uoms as $u): ?>
        <tr>
          <td class="py-2 font-medium"><?= e($u['name']) ?></td>
          <td class="py-2 text-slate-600"><?= rtrim(rtrim(number_format((float)$u['factor'], 4), '0'), '.') ?> <?= e($product['unit']) ?></td>
          <td class="py-2 text-right">
            <form method="POST" onsubmit="return confirm('Remove this unit?');"><?= CSRF::field() ?><input type="hidden" name="action" value="del_uom"><input type="hidden" name="product_id" value="<?= $pid ?>"><input type="hidden" name="uom_id" value="<?= $u['id'] ?>"><button class="text-xs text-red-600 hover:text-red-700">Remove</button></form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <form method="POST" class="flex flex-wrap items-end gap-3">
      <?= CSRF::field() ?><input type="hidden" name="action" value="add_uom"><input type="hidden" name="product_id" value="<?= $pid ?>">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Unit name</label><input name="name" required maxlength="50" placeholder="Carton" class="px-3 py-2 border border-slate-300 rounded-lg text-sm w-32"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">= how many <?= e($product['unit']) ?></label><input type="number" name="factor" step="0.0001" min="0.0001" required placeholder="12" class="px-3 py-2 border border-slate-300 rounded-lg text-sm w-32 text-right"></div>
      <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">Add unit</button>
    </form>
  </div>

  <!-- Barcodes -->
  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
    <h3 class="text-sm font-semibold text-slate-700 mb-1">Barcodes</h3>
    <p class="text-xs text-slate-500 mb-3">Scanned at the till to add this product. A barcode may map to a pack unit.</p>
    <table class="w-full text-sm mb-3">
      <tbody class="divide-y divide-slate-100">
        <?php if (!$barcodes): ?><tr><td class="py-3 text-slate-400">No barcodes yet.</td></tr><?php endif; ?>
        <?php foreach ($barcodes as $b): ?>
        <tr>
          <td class="py-2 font-mono"><?= e($b['barcode']) ?></td>
          <td class="py-2 text-slate-500"><?= $b['uom_name'] ? e($b['uom_name']) : e($product['unit']) . ' (base)' ?></td>
          <td class="py-2 text-right">
            <form method="POST"><?= CSRF::field() ?><input type="hidden" name="action" value="del_barcode"><input type="hidden" name="product_id" value="<?= $pid ?>"><input type="hidden" name="barcode_id" value="<?= $b['id'] ?>"><button class="text-xs text-red-600 hover:text-red-700">Remove</button></form>
          </td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <form method="POST" class="flex flex-wrap items-end gap-3">
      <?= CSRF::field() ?><input type="hidden" name="action" value="add_barcode"><input type="hidden" name="product_id" value="<?= $pid ?>">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Barcode</label><input name="barcode" required maxlength="64" placeholder="Scan or type" class="px-3 py-2 border border-slate-300 rounded-lg text-sm w-48 font-mono"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Sells as</label>
        <select name="uom_id" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
          <option value=""><?= e($product['unit']) ?> (base)</option>
          <?php foreach ($uoms as $u): ?><option value="<?= $u['id'] ?>"><?= e($u['name']) ?></option><?php endforeach; ?>
        </select></div>
      <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">Add barcode</button>
    </form>
  </div>
  <?php endif; ?>
</div>
<?php
renderView('', ['pageTitle' => 'Units & Barcodes', 'content' => ob_get_clean()]);
