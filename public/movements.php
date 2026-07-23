<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$tenantId = Tenant::id();
$filters = [
    'product_id' => Sanitize::int($_GET['product_id'] ?? 0),
    'type'       => $_GET['type'] ?? '',
    'from'       => Sanitize::date($_GET['from'] ?? '') ?? date('Y-m-d', strtotime('-7 days')),
    'to'         => Sanitize::date($_GET['to'] ?? '') ?? date('Y-m-d'),
];

// CSV export (full filtered set, not just current page).
if (isset($_GET['export'])) {
    $all = InventoryModel::allMovements($tenantId, $filters, 1);
    // Pull every page's worth: re-query with a large page size by iterating.
    $rows = [];
    $page = 1;
    do {
        $res  = InventoryModel::allMovements($tenantId, $filters, $page);
        $rows = array_merge($rows, $res['data']);
        $page++;
    } while ($page <= $res['pagination']['totalPages']);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="stock_log_' . $filters['from'] . '_' . $filters['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Date/Time','Product','Unit','Type','Qty Change','Reference','Notes']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['created_at'], $r['product_name'], $r['unit'], $r['movement_type'],
            $r['quantity'],
            ($r['movement_type'] === 'sale' && $r['reference_id']) ? ('Sale #' . $r['reference_id']) : '',
            $r['notes'],
        ]);
    }
    fclose($out);
    exit;
}

$page     = max(1, (int)($_GET['page'] ?? 1));
$result   = InventoryModel::allMovements($tenantId, $filters, $page);
$moves    = $result['data'];
$pg       = $result['pagination'];
$products = ProductModel::allActive();
$baseUrl  = BASE_URL . '/movements.php?' . http_build_query(array_filter([
    'product_id' => $filters['product_id'],
    'type'       => $filters['type'],
    'from'       => $filters['from'],
    'to'         => $filters['to'],
]));

ob_start(); ?>
<form class="flex flex-wrap gap-2 mb-5 items-center" method="GET">
  <input type="date" name="from" value="<?= e($filters['from']) ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <span class="text-slate-400 text-sm">to</span>
  <input type="date" name="to" value="<?= e($filters['to']) ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <select name="type" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <option value="">All Types</option>
    <?php foreach (['sale','adjustment','opening','closing','void'] as $t): ?>
    <option value="<?= $t ?>" <?= $filters['type']===$t?'selected':'' ?>><?= ucfirst($t) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="product_id" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <option value="">All Products</option>
    <?php foreach ($products as $p): ?>
    <option value="<?= $p['id'] ?>" <?= (int)$filters['product_id']===(int)$p['id']?'selected':'' ?>><?= e($p['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 rounded-lg text-sm">Filter</button>
  <a href="<?= e($baseUrl) ?>&export=1" class="px-4 py-2 border border-slate-300 bg-white rounded-lg text-sm hover:bg-slate-50">⬇ CSV Export</a>
</form>

<div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Date/Time</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Unit</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Type</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Qty Change</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Reference</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($moves)): ?>
        <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">No stock changes for this period.</td></tr>
        <?php else: foreach ($moves as $m):
          $parsed = parseMovementNotes($m['notes'] ?? '');
        ?>
        <tr class="hover:bg-slate-50">
          <td class="px-4 py-3 text-slate-500 text-xs whitespace-nowrap"><?= $m['created_at'] ?></td>
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($m['product_name']) ?></td>
          <td class="px-4 py-3 text-slate-500"><?= e($m['unit']) ?></td>
          <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= movementBadge($m['movement_type']) ?>"><?= ucfirst($m['movement_type']) ?></span></td>
          <td class="px-4 py-3 text-right font-mono <?= $m['quantity'] >= 0 ? 'text-green-700' : 'text-red-600' ?>">
            <?= ($m['quantity'] >= 0 ? '+' : '') . number_format($m['quantity'], 2) ?>
          </td>
          <td class="px-4 py-3 text-xs">
            <?php if ($m['movement_type'] === 'sale' && $m['reference_id']): ?>
            <a href="<?= BASE_URL ?>/sales.php?action=view&id=<?= (int)$m['reference_id'] ?>" class="text-blue-600 hover:underline">Sale #<?= (int)$m['reference_id'] ?></a>
            <?php else: ?><span class="text-slate-300">-</span><?php endif; ?>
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
  </div>
  <?php if ($pg['totalPages'] > 1): ?>
  <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Stock Changes', 'content' => $content]);
