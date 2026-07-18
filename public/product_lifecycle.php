<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
Plan::requirePro(); // Pro-only analytics (FR-PLAN-02)

$tenantId  = Tenant::id();
$productId = Sanitize::int($_GET['product_id'] ?? 0);
$products  = ProductModel::allActive();

// ── State A: no product chosen — selector ────────────────────────────────────────
if (!$productId) {
    ob_start(); ?>
    <div class="max-w-lg bg-white rounded-xl border border-slate-100 shadow-sm p-6">
      <h2 class="text-base font-semibold text-slate-800 mb-1">Product Lifecycle</h2>
      <p class="text-sm text-slate-500 mb-5">Choose a product to see its full stock and profit history.</p>
      <form method="GET" class="flex gap-2">
        <select name="product_id" required class="flex-1 px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <option value="">— Select a product —</option>
          <?php foreach ($products as $p): ?>
          <option value="<?= $p['id'] ?>"><?= e($p['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <button type="submit" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg text-sm whitespace-nowrap">View Lifecycle</button>
      </form>
    </div>
    <?php
    renderView('', ['pageTitle' => 'Product Lifecycle', 'content' => ob_get_clean()]);
    exit;
}

// ── State B: product chosen ──────────────────────────────────────────────────────
$product = ProductModel::find($productId);
if (!$product) {
    http_response_code(404);
    require VIEW_PATH . '/errors/404.php';
    exit;
}

$sum      = ProductLifecycleModel::summary($tenantId, $productId);
$tlPage   = max(1, (int)($_GET['p'] ?? 1));
$timeline = ProductLifecycleModel::dailyTimeline($tenantId, $productId, $tlPage);
$tlBase   = BASE_URL . '/product_lifecycle.php?product_id=' . $productId;
$margin   = ($product['cost_price'] > 0)
            ? round(($product['selling_price'] - $product['cost_price']) / $product['cost_price'] * 100, 1) : 0;

ob_start(); ?>
<a href="<?= BASE_URL ?>/product_lifecycle.php" class="text-sm text-blue-600 hover:underline mb-4 inline-block">← Choose another product</a>

<!-- Header -->
<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6 mb-6">
  <div class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h2 class="text-lg font-bold text-slate-900"><?= e($product['name']) ?></h2>
      <p class="text-sm text-slate-500"><?= e($product['category_name']) ?> · <?= e($product['unit']) ?></p>
    </div>
    <div class="text-sm text-right">
      <p class="text-slate-500">Cost <?= money($product['cost_price']) ?> · Price <?= money($product['selling_price']) ?></p>
      <p class="text-green-700 font-medium">Margin <?= $margin ?>%</p>
      <p class="text-slate-500">First stocked: <?= $sum['firstMovement'] ? e(date('d M Y', strtotime($sum['firstMovement']))) : '—' ?></p>
    </div>
  </div>
</div>

<!-- Summary cards -->
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-6">
  <?php
  $cards = [
    ['Current Stock',       number_format($sum['currentQty'], 2) . ' ' . $product['unit'], ''],
    ['Total Units Stocked', number_format($sum['totalStocked'], 2), ''],
    ['Total Units Sold',    number_format($sum['totalSold'], 2), ''],
    ['Avg Daily Sales',     number_format($sum['avgDailySales'], 2), ''],
    ['Total Revenue',       number_format($sum['revenue'], 2), CURRENCY_SYMBOL],
    ['Total COGS',          number_format($sum['cogs'], 2), CURRENCY_SYMBOL],
    ['Total Gross Profit',  number_format($sum['grossProfit'], 2), CURRENCY_SYMBOL],
    ['Projected Stock-Out', $sum['daysToStockOut'] === null ? '∞' : (int)$sum['daysToStockOut'] . ' days', ''],
  ];
  foreach ($cards as [$label, $value, $prefix]): ?>
  <div class="bg-white rounded-xl p-4 border border-slate-100 shadow-sm">
    <p class="text-xs font-medium text-slate-500 mb-2"><?= $label ?></p>
    <p class="text-lg font-bold text-slate-900"><?= $prefix ?><?= $value ?></p>
  </div>
  <?php endforeach; ?>
</div>

<!-- Day-by-day timeline -->
<div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden mb-6">
  <div class="px-5 py-4 border-b border-slate-100"><h3 class="text-sm font-semibold text-slate-800">Day-by-Day Timeline</h3></div>
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Opening Qty</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Units Sold</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Adjustments</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Closing Qty</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Variance</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($timeline['data'])): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No day records yet for this product.</td></tr>
        <?php else: foreach ($timeline['data'] as $d): ?>
        <tr>
          <td class="px-4 py-3 text-slate-600"><?= e($d['date']) ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format((float)$d['opening_qty'], 2) ?></td>
          <td class="px-4 py-3 text-right font-mono text-red-600"><?= number_format((float)$d['units_sold'], 2) ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format((float)$d['adjustments'], 2) ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= $d['closing_qty'] !== null ? number_format((float)$d['closing_qty'], 2) : '—' ?></td>
          <td class="px-4 py-3 text-right font-mono <?= $d['variance'] === null ? 'text-slate-400' : ((float)$d['variance'] > 0 ? 'text-green-600' : ((float)$d['variance'] < 0 ? 'text-red-600' : 'text-slate-500')) ?>">
            <?= $d['variance'] !== null ? ((float)$d['variance'] > 0 ? '+' : '') . number_format((float)$d['variance'], 2) : '—' ?>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($timeline['pagination']['totalPages'] > 1): ?>
  <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($timeline['pagination'], $tlBase) ?></div>
  <?php endif; ?>
</div>

<!-- Full movement log for this product -->
<?php $moves = InventoryModel::movements($productId, [], 1); ?>
<div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
  <div class="px-5 py-4 border-b border-slate-100 flex items-center justify-between">
    <h3 class="text-sm font-semibold text-slate-800">Recent Stock Movements</h3>
    <a href="<?= BASE_URL ?>/inventory.php?movements=<?= $productId ?>" class="text-xs text-blue-600 hover:underline">Full history →</a>
  </div>
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Date/Time</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Type</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Qty Change</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($moves['data'])): ?>
        <tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No movements.</td></tr>
        <?php else: foreach ($moves['data'] as $m):
          $parsed = parseMovementNotes($m['notes'] ?? '');
        ?>
        <tr>
          <td class="px-4 py-3 text-slate-500 text-xs"><?= $m['created_at'] ?></td>
          <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= movementBadge($m['movement_type']) ?>"><?= ucfirst($m['movement_type']) ?></span></td>
          <td class="px-4 py-3 text-right font-mono <?= $m['quantity'] >= 0 ? 'text-green-700' : 'text-red-600' ?>"><?= ($m['quantity'] >= 0 ? '+' : '') . number_format($m['quantity'], 2) ?></td>
          <td class="px-4 py-3 text-slate-600 text-xs">
            <?php if ($parsed['reason']): ?><span class="inline-block px-2 py-0.5 rounded text-xs font-semibold bg-amber-100 text-amber-800 border border-amber-200 mr-1"><?= e($parsed['reason']) ?></span><?php endif; ?>
            <?= e($parsed['text']) ?>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Product Lifecycle — ' . $product['name'], 'content' => $content]);
