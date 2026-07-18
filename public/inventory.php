<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $productId = Sanitize::int($_POST['product_id'] ?? 0);
    $delta     = Sanitize::decimal($_POST['delta'] ?? 0);
    $note      = Sanitize::string($_POST['note'] ?? '');
    if (!$note) { Flash::error('A reason/note is required for adjustments.'); }
    else {
        $ok = InventoryModel::adjust($productId, $delta, $note);
        $ok ? Flash::success('Inventory adjusted.') : Flash::error('Adjustment would result in negative stock. Blocked.');
    }
    redirect('inventory.php');
}

// Movements view
if (isset($_GET['movements'])) {
    $productId = Sanitize::int($_GET['movements']);
    $product   = ProductModel::find($productId);
    if (!$product) {
        http_response_code(404);
        require VIEW_PATH . '/errors/404.php';
        exit;
    }
    $filters = [
        'type' => $_GET['type'] ?? '',
        'from' => Sanitize::date($_GET['from'] ?? '') ?? '',
        'to'   => Sanitize::date($_GET['to'] ?? '') ?? '',
    ];
    $page    = max(1,(int)($_GET['page']??1));
    $result  = InventoryModel::movements($productId, $filters, $page);
    $moves   = $result['data'];
    $pg      = $result['pagination'];
    $summary = InventoryModel::movementSummary($productId, $filters);
    $baseUrl = BASE_URL . '/inventory.php?movements=' . $productId . '&' . http_build_query(array_filter($filters));

    ob_start(); ?>
    <a href="<?= BASE_URL ?>/inventory.php" class="text-sm text-blue-600 hover:underline mb-4 inline-block">← Back to Inventory</a>
    <h2 class="text-base font-semibold text-slate-800 mb-4">Stock Movements — <?= e($product['name']) ?></h2>

    <!-- Summary strip for the filtered period -->
    <div class="grid grid-cols-3 gap-3 mb-5">
      <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-4">
        <p class="text-xs font-medium text-slate-500 mb-1">Total In</p>
        <p class="text-lg font-bold text-green-700">+<?= number_format((float)$summary['total_in'], 2) ?></p>
      </div>
      <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-4">
        <p class="text-xs font-medium text-slate-500 mb-1">Total Out</p>
        <p class="text-lg font-bold text-red-600"><?= number_format((float)$summary['total_out'], 2) ?></p>
      </div>
      <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-4">
        <p class="text-xs font-medium text-slate-500 mb-1">Net Change</p>
        <p class="text-lg font-bold <?= (float)$summary['net'] >= 0 ? 'text-green-700' : 'text-red-600' ?>">
          <?= ((float)$summary['net'] >= 0 ? '+' : '') . number_format((float)$summary['net'], 2) ?>
        </p>
      </div>
    </div>

    <!-- Filters -->
    <form class="flex flex-wrap gap-3 mb-5" method="GET">
      <input type="hidden" name="movements" value="<?= $productId ?>">
      <select name="type" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
        <option value="">All Types</option>
        <?php foreach(['sale','adjustment','opening','closing','void'] as $t): ?>
        <option value="<?= $t ?>" <?= $filters['type']===$t?'selected':''?>><?= ucfirst($t) ?></option>
        <?php endforeach; ?>
      </select>
      <input type="date" name="from" value="<?= $filters['from'] ?>"
             class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
      <input type="date" name="to" value="<?= $filters['to'] ?>"
             class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
      <button type="submit" class="px-4 py-2 bg-slate-100 rounded-lg text-sm">Filter</button>
    </form>

    <div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Date/Time</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Type</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Quantity</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php if (empty($moves)): ?>
          <tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No movements found.</td></tr>
          <?php else: foreach ($moves as $m):
            $parsed = parseMovementNotes($m['notes'] ?? '');
          ?>
          <tr>
            <td class="px-4 py-3 text-slate-500"><?= $m['created_at'] ?></td>
            <td class="px-4 py-3">
              <span class="px-2 py-0.5 rounded text-xs font-medium <?= movementBadge($m['movement_type']) ?>"><?= ucfirst($m['movement_type']) ?></span>
            </td>
            <td class="px-4 py-3 text-right font-mono <?= $m['quantity'] >= 0 ? 'text-green-700' : 'text-red-600' ?>">
              <?= ($m['quantity'] >= 0 ? '+' : '') . number_format($m['quantity'], 2) ?>
            </td>
            <td class="px-4 py-3 text-slate-600 text-xs">
              <?php if ($parsed['reason']): ?>
              <span class="inline-block px-2 py-0.5 rounded text-xs font-semibold bg-amber-100 text-amber-800 border border-amber-200 mr-1"><?= e($parsed['reason']) ?></span>
              <?php endif; ?>
              <?= e($parsed['text']) ?>
            </td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
      <?php if ($pg['totalPages'] > 1): ?>
      <div class="px-4 py-3 border-t"><?= paginationHtml($pg, $baseUrl) ?></div>
      <?php endif; ?>
    </div>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Stock Movements', 'content' => $content]);
    exit;
}

// Main inventory list
$page   = max(1,(int)($_GET['page']??1));
$result = InventoryModel::all($page);
$items  = $result['data'];
$pg     = $result['pagination'];
$total  = InventoryModel::totalValue();
$baseUrl = BASE_URL . '/inventory.php?';

ob_start(); ?>

<div class="flex items-center justify-between mb-5">
  <div class="bg-blue-50 border border-blue-200 rounded-lg px-4 py-2 text-sm">
    Total Inventory Value: <strong class="text-blue-700"><?= money($total) ?></strong>
  </div>
</div>

<!-- Adjust modal trigger -->
<div id="adjust-modal" class="fixed inset-0 bg-black/50 z-50 flex items-center justify-center hidden">
  <div class="bg-white rounded-xl p-6 w-full max-w-sm shadow-xl">
    <h3 class="font-semibold text-slate-800 mb-4">Adjust Inventory</h3>
    <form method="POST" class="space-y-4">
      <?= CSRF::field() ?>
      <input type="hidden" name="product_id" id="adj-product-id">
      <p class="text-sm text-slate-600">Product: <strong id="adj-product-name"></strong></p>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">
          Quantity Change (positive = add, negative = remove)
        </label>
        <input type="number" name="delta" step="0.01" required id="adj-delta"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Reason / Note *</label>
        <input type="text" name="note" required maxlength="500"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"
               placeholder="Required — explain this adjustment">
      </div>
      <div class="flex gap-2">
        <button type="submit" class="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium">Save</button>
        <button type="button" onclick="document.getElementById('adjust-modal').classList.add('hidden')"
                class="px-4 py-2 border border-slate-300 rounded-lg text-sm">Cancel</button>
      </div>
    </form>
  </div>
</div>

<div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Quantity</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Cost Price</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Inv. Value</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($items)): ?>
        <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">No inventory records.</td></tr>
        <?php else: foreach ($items as $item): ?>
        <tr class="hover:bg-slate-50">
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($item['name']) ?> <span class="text-slate-400 text-xs"><?= e($item['unit']) ?></span></td>
          <td class="px-4 py-3 text-slate-500"><?= e($item['category_name']) ?></td>
          <td class="px-4 py-3 text-right font-mono <?= $item['quantity'] <= $item['reorder_level'] ? 'text-amber-600 font-bold' : '' ?>">
            <?= number_format($item['quantity'], 2) ?>
          </td>
          <td class="px-4 py-3 text-right text-slate-600"><?= money($item['cost_price']) ?></td>
          <td class="px-4 py-3 text-right font-medium"><?= money($item['inventory_value']) ?></td>
          <td class="px-4 py-3">
            <?php
            $badges = ['Out of Stock'=>'bg-red-100 text-red-700','Low'=>'bg-amber-100 text-amber-700','OK'=>'bg-green-100 text-green-700'];
            $bc = $badges[$item['stock_status']] ?? 'bg-slate-100 text-slate-700';
            ?><span class="px-2 py-0.5 rounded text-xs font-medium <?= $bc ?>"><?= $item['stock_status'] ?></span>
          </td>
          <td class="px-4 py-3 text-right">
            <button onclick="openAdjust(<?= $item['product_id'] ?>, '<?= e(addslashes($item['name'])) ?>')"
                    class="text-blue-600 hover:underline text-xs mr-3">Adjust</button>
            <a href="?movements=<?= $item['product_id'] ?>"
               class="inline-block px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-xs font-medium">History</a>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pg['totalPages'] > 1): ?>
  <div class="px-4 py-3 border-t"><?= paginationHtml($pg, $baseUrl) ?></div>
  <?php endif; ?>
</div>

<script>
function openAdjust(id, name) {
  document.getElementById('adj-product-id').value = id;
  document.getElementById('adj-product-name').textContent = name;
  document.getElementById('adj-delta').value = '';
  document.getElementById('adjust-modal').classList.remove('hidden');
}
</script>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Inventory', 'content' => $content]);
