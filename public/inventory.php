<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if (($_GET['ajax'] ?? '') === 'onhand') {
    $loc = Tier::feature('locations') && !empty($_GET['loc']) ? (int)$_GET['loc'] : null;
    try {
        if (!Permission::canUseLocation($loc, Tenant::id())) throw new RuntimeException('No access to that location.');
        $q = Ims\Modules\Stock\Stock::onHandAt(Tenant::id(), Sanitize::int($_GET['pid'] ?? 0), $loc);
        jsonResponse(['ok' => true, 'qty' => fmt_qty(Ims\Modules\Stock\Qty::float($q), false)]);
    } catch (RuntimeException $e) {
        jsonResponse(['ok' => false, 'error' => $e->getMessage()], 422);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $productId = Sanitize::int($_POST['product_id'] ?? 0);
    $note      = Sanitize::string($_POST['note'] ?? '');
    $count     = trim((string)($_POST['count'] ?? ''));
    $seen      = trim((string)($_POST['seen'] ?? ''));
    $adjLoc    = Tier::feature('locations') && !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null;
    if (!$note) Flash::error('Add a short reason for this change.');
    elseif (!preg_match('/^\d+(\.\d{1,4})?$/', $count) || !preg_match('/^\d+(\.\d{1,4})?$/', $seen)) Flash::error('Type the stock as a number with at most 4 decimals.');
    elseif (!Permission::canUseLocation($adjLoc, Tenant::id())) Flash::error('You do not have access to that location.');
    else {
        try {
            $d = Database::transaction(fn() => Ims\Modules\Stock\Stock::countIfUnchanged(Tenant::id(), $productId, $count, $seen, $note, $adjLoc), retry: true);
            AuditModel::log('stock.adjust', 'product', $productId, ['quantity' => $seen], ['quantity' => $count, 'delta' => $d, 'note' => $note, 'location_id' => $adjLoc]);
            Flash::success($d == 0 ? 'No change: stock already matched.' : 'Stock updated.');
        } catch (RuntimeException $e) {
            Flash::error($e->getMessage());
        }
    }
    redirect('inventory.php');
}

// Read list filters once (shared by the list, the export, and the pagination base URL).
$listFilters = [
    'search'   => trim($_GET['q'] ?? ''),
    'status'   => in_array($_GET['status'] ?? '', ['out', 'low', 'ok'], true) ? $_GET['status'] : '',
    'category' => (int)($_GET['category'] ?? 0),
];

$canMoney = Permission::can('financials.view');

// CSV export (backlog B3): same filters as the list, streamed as a download.
if (($_GET['export'] ?? '') === 'csv') {
    $rows = InventoryModel::exportRows($listFilters);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="inventory_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    csv_put($out, $canMoney ? ['Product', 'Unit', 'Category', 'Quantity', 'Cost price', 'Selling price', 'Inventory value', 'Reorder level', 'Status']
                            : ['Product', 'Unit', 'Category', 'Quantity', 'Selling price', 'Reorder level', 'Status']);
    foreach ($rows as $r) {
        csv_put($out, $canMoney
            ? [$r['name'], $r['unit'], $r['category_name'], $r['quantity'], Money::input((int)$r['cost_price']), Money::input((int)$r['selling_price']), Money::input((int)$r['inventory_value']), $r['reorder_level'], $r['stock_status']]
            : [$r['name'], $r['unit'], $r['category_name'], $r['quantity'], Money::input((int)$r['selling_price']), $r['reorder_level'], $r['stock_status']]);
    }
    fclose($out);
    exit;
}

// ── Stock Changes view (one product's movement history) ──────────────────────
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
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $result  = InventoryModel::movements($productId, $filters, $page);
    $moves   = $result['data'];
    $pg      = $result['pagination'];
    $summary = InventoryModel::movementSummary($productId, $filters);
    $baseUrl = BASE_URL . '/inventory.php?movements=' . $productId . '&' . http_build_query(array_filter($filters));

    ob_start(); ?>
    <a href="<?= BASE_URL ?>/inventory.php" class="inline-flex items-center gap-1 text-sm font-semibold text-primary-strong hover:text-primary mb-4">
      <?= ui_icon('chevron-r', 'w-4 h-4 rotate-180', 2.2) ?> Back to Inventory
    </a>

    <?= ui_page_header('Stock Changes: ' . $product['name'], [
          'subtitle' => 'Every increase or decrease in this product\'s stock, and why. Filter by type or date.',
          'size'     => 'md',
    ]) ?>

    <!-- Summary strip for the filtered period -->
    <div class="grid grid-cols-3 gap-3 mb-5">
      <?= ui_stat(['label' => 'Total in',    'value' => '+' . fmt_qty((float)$summary['total_in'])]) ?>
      <?= ui_stat(['label' => 'Total out',   'value' => fmt_qty((float)$summary['total_out'])]) ?>
      <?= ui_stat(['label' => 'Net change',  'value' => ((float)$summary['net'] >= 0 ? '+' : '') . fmt_qty((float)$summary['net'])]) ?>
    </div>

    <!-- Filters -->
    <form class="flex flex-wrap items-end gap-3 mb-5" method="GET">
      <input type="hidden" name="movements" value="<?= $productId ?>">
      <?= ui_field(
            '<select name="type" class="px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">'
            . '<option value="">All types</option>'
            . implode('', array_map(fn($t) => '<option value="' . $t . '"' . ($filters['type'] === $t ? ' selected' : '') . '>' . ucfirst($t) . '</option>',
                      ['sale','purchase','adjustment','opening','closing','return','void','transfer']))
            . '</select>',
            ['label' => 'Type']
      ) ?>
      <?= ui_field('<input type="date" name="from" value="' . e($filters['from']) . '" class="px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">', ['label' => 'From']) ?>
      <?= ui_field('<input type="date" name="to" value="' . e($filters['to']) . '" class="px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">', ['label' => 'To']) ?>
      <?= ui_btn('Apply filters', ['type' => 'submit', 'variant' => 'ghost', 'icon' => 'filter']) ?>
    </form>

    <?= ui_table_open([
          ['label' => 'Date / time'], ['label' => 'Type'],
          ['label' => 'Quantity', 'align' => 'right'], ['label' => 'Notes'],
    ]) ?>
      <?php if (empty($moves)): ?>
      <tr><td colspan="4" class="px-4 py-12"><?= ui_empty(['icon' => 'history', 'title' => 'No stock changes found', 'body' => 'Try widening the date range or clearing the type filter.']) ?></td></tr>
      <?php else: foreach ($moves as $m): $parsed = parseMovementNotes($m['notes'] ?? ''); ?>
      <tr class="hover:bg-surface-2 border-b border-line last:border-0">
        <td class="px-4 py-3 text-sm text-ink-2 mono"><?= e($m['created_at']) ?></td>
        <td class="px-4 py-3">
          <span class="inline-flex px-2 py-0.5 rounded-full text-xs font-semibold <?= movementBadge($m['movement_type']) ?>"><?= ucfirst($m['movement_type']) ?></span>
        </td>
        <td class="px-4 py-3 text-right mono font-semibold <?= $m['quantity'] >= 0 ? 'text-success-fg' : 'text-danger-fg' ?>">
          <?= ($m['quantity'] >= 0 ? '+' : '') . fmt_qty($m['quantity']) ?>
        </td>
        <td class="px-4 py-3 text-ink-2 text-xs">
          <?php if ($parsed['reason']): ?>
          <span class="inline-block px-2 py-0.5 rounded-full text-xs font-semibold bg-warning-bg text-warning-fg mr-1"><?= e($parsed['reason']) ?></span>
          <?php endif; ?>
          <?= e($parsed['text']) ?>
        </td>
      </tr>
      <?php endforeach; endif; ?>
    <?= ui_table_close() ?>
    <?php if ($pg['totalPages'] > 1): ?>
    <div class="mt-4"><?= paginationHtml($pg, $baseUrl) ?></div>
    <?php endif; ?>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Stock Changes', 'content' => $content]);
    exit;
}

// ── Purchase history view (backlog H1): where this product was received, and from whom ──
if (isset($_GET['purchases'])) {
    if (!class_exists('Tier') || !Tier::feature('purchasing')) { redirect('inventory.php'); }
    $productId = Sanitize::int($_GET['purchases']);
    $product   = ProductModel::find($productId);
    if (!$product) {
        http_response_code(404);
        require VIEW_PATH . '/errors/404.php';
        exit;
    }
    $history = PurchaseOrderModel::historyForProduct($productId);

    // Vendor roll-up from the receipt rows.
    $vendors = []; $totalQty = 0.0; $totalSpent = 0;
    foreach ($history as $h) {
        $vendors[$h['supplier_name']] = ($vendors[$h['supplier_name']] ?? 0) + (float)$h['quantity'];
        $totalQty   += (float)$h['quantity'];
        $totalSpent += (int)$h['line_total'];
    }

    ob_start(); ?>
    <a href="<?= BASE_URL ?>/inventory.php" class="inline-flex items-center gap-1 text-sm font-semibold text-primary-strong hover:text-primary mb-4">
      <?= ui_icon('chevron-r', 'w-4 h-4 rotate-180', 2.2) ?> Back to Inventory
    </a>
    <?= ui_page_header('Purchase history: ' . $product['name'], [
          'subtitle' => 'Every time this product was received, and the vendor it came from.',
          'size'     => 'md',
    ]) ?>

    <?php if (empty($history)): ?>
      <?= ui_panel_open() ?>
      <?= ui_empty([
            'icon'  => 'truck',
            'title' => 'No purchases recorded yet',
            'body'  => 'This product has not been received through a purchase order. Receive it via Purchasing to build its vendor history.',
      ]) ?>
      <?= ui_panel_close() ?>
    <?php else: ?>
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mb-5">
        <?= ui_stat(['label' => count($vendors) === 1 ? 'Vendor' : 'Vendors', 'value' => count($vendors)]) ?>
        <?= ui_stat(['label' => 'Total received', 'value' => number_format($totalQty, 2) . ' ' . $product['unit']]) ?>
        <?php if ($canMoney): ?><?= ui_stat(['label' => 'Total spent', 'value' => Money::format($totalSpent), 'prefix' => CURRENCY_SYMBOL]) ?><?php endif; ?>
      </div>
      <div class="flex flex-wrap gap-2 mb-4">
        <?php foreach ($vendors as $vname => $vqty): ?>
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-secondary-soft text-secondary-strong">
          <?= e($vname) ?> <span class="opacity-70 mono"><?= fmt_qty($vqty) ?></span>
        </span>
        <?php endforeach; ?>
      </div>
      <?= ui_table_open([
            ['label' => 'Received'], ['label' => 'Vendor'],
            ['label' => 'Quantity', 'align' => 'right'], ...($canMoney ? [['label' => 'Unit cost', 'align' => 'right'], ['label' => 'Total', 'align' => 'right']] : []), ['label' => 'Reference'],
      ]) ?>
        <?php foreach ($history as $h): ?>
        <tr class="hover:bg-surface-2 border-b border-line last:border-0">
          <td class="px-4 py-3 text-sm text-ink-2 mono"><?= date('d M Y, H:i', strtotime($h['received_at'])) ?></td>
          <td class="px-4 py-3 text-sm font-semibold text-ink"><?= e($h['supplier_name']) ?></td>
          <td class="px-4 py-3 text-right mono"><?= fmt_qty($h['quantity']) ?></td>
          <?php if ($canMoney): ?><td class="px-4 py-3 text-right mono text-ink-2"><?= money($h['unit_cost']) ?></td>
          <td class="px-4 py-3 text-right mono font-semibold text-ink"><?= money($h['line_total']) ?></td><?php endif; ?>
          <td class="px-4 py-3 text-xs text-ink-3 mono">PO #<?= (int)$h['po_id'] ?> &middot; GRN #<?= (int)$h['grn_id'] ?></td>
        </tr>
        <?php endforeach; ?>
      <?= ui_table_close() ?>
    <?php endif; ?>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Purchase history', 'content' => $content]);
    exit;
}

// ── Main inventory list ──────────────────────────────────────────────────────
$page   = max(1, (int)($_GET['page'] ?? 1));
$result = InventoryModel::all($page, null, $listFilters);
$items  = $result['data'];
$pg     = $result['pagination'];
$total  = $canMoney ? InventoryModel::totalValue() : 0;
$cats   = Database::fetchAll('SELECT id, name FROM categories WHERE tenant_id = ? ORDER BY name', [Tenant::id()]);
$showPurchases = class_exists('Tier') && Tier::feature('purchasing'); // H1: purchase-history CTA (Enterprise)

// Query strings that preserve the current filters (for pagination, chips, export).
$keep      = array_filter(['q' => $listFilters['search'], 'category' => $listFilters['category'] ?: null]);
$chipBase  = BASE_URL . '/inventory.php' . ($keep ? '?' . http_build_query($keep) : '');
$baseUrl   = BASE_URL . '/inventory.php?' . http_build_query(array_filter([
                'q' => $listFilters['search'], 'status' => $listFilters['status'], 'category' => $listFilters['category'] ?: null,
             ])) . '&';
$exportUrl = BASE_URL . '/inventory.php?export=csv' . ($keep ? '&' . http_build_query($keep) : '')
           . ($listFilters['status'] ? '&status=' . $listFilters['status'] : '');

ob_start(); ?>

<div x-data="inventoryAdjust" data-onhand="<?= BASE_URL ?>/inventory.php?ajax=onhand">

  <?= ui_page_header('Inventory', [
        'subtitle' => 'Stock on hand, value, and status for every product.',
        'actions'  => ui_export($exportUrl),
  ]) ?>

  <!-- Total value + filter toolbar -->
  <div class="grid grid-cols-1 sm:grid-cols-4 gap-3 mb-4">
    <?php if ($canMoney): ?><?= ui_stat(['label' => 'Total inventory value', 'value' => Money::format($total), 'prefix' => CURRENCY_SYMBOL]) ?><?php endif; ?>
    <div class="sm:col-span-3">
      <form method="GET" class="flex flex-wrap items-center gap-2">
        <div class="flex items-center gap-2 flex-1 min-w-[200px] px-3 py-2 bg-surface border border-line rounded-lg shadow-sm">
          <?= ui_icon('search', 'w-4 h-4 text-ink-3', 2) ?>
          <input type="text" name="q" value="<?= e($listFilters['search']) ?>" placeholder="Search products..."
                 class="flex-1 min-w-0 bg-transparent outline-none text-sm text-ink">
        </div>
        <select name="category" class="px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink shadow-sm">
          <option value="0">All categories</option>
          <?php foreach ($cats as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $listFilters['category'] === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
          <?php endforeach; ?>
        </select>
        <?php if ($listFilters['status']): ?><input type="hidden" name="status" value="<?= e($listFilters['status']) ?>"><?php endif; ?>
        <?= ui_btn('Search', ['type' => 'submit', 'variant' => 'ghost', 'size' => 'sm']) ?>
      </form>
    </div>
  </div>

  <!-- Status filter chips (backlog B2) -->
  <div class="flex flex-wrap items-center gap-2 mb-4">
    <?php foreach (['' => 'All', 'ok' => 'In stock', 'low' => 'Low', 'out' => 'Out of stock'] as $val => $lbl):
      $href = $chipBase . ($val ? (($keep ? '&' : '?') . 'status=' . $val) : '');
      echo ui_filter_chip($lbl, $listFilters['status'] === $val, 'href="' . e($href) . '"');
    endforeach; ?>
  </div>

  <?= ui_table_open([
        ['label' => 'Product'], ['label' => 'Category'],
        ['label' => 'Quantity', 'align' => 'right'], ...($canMoney ? [['label' => 'Cost price', 'align' => 'right'], ['label' => 'Inv. value', 'align' => 'right']] : []),
        ['label' => 'Status'], ['label' => 'Actions', 'align' => 'right'],
  ]) ?>
    <?php if (empty($items)): ?>
    <tr><td colspan="<?= $canMoney ? 7 : 5 ?>" class="px-4 py-12"><?= ui_empty(['icon' => 'box', 'title' => 'No products match', 'body' => 'Clear the search or filters to see everything.']) ?></td></tr>
    <?php else: foreach ($items as $item):
      $tone = $item['stock_status'] === 'Out of Stock' ? 'danger' : ($item['stock_status'] === 'Low' ? 'warning' : 'success');
    ?>
    <tr class="hover:bg-surface-2 border-b border-line last:border-0">
      <td class="px-4 py-3 text-sm"><span class="font-semibold text-ink"><?= e($item['name']) ?></span> <span class="text-ink-3 text-xs"><?= e($item['unit']) ?></span></td>
      <td class="px-4 py-3 text-sm text-ink-2"><?= e($item['category_name']) ?></td>
      <td class="px-4 py-3 text-right mono <?= $item['quantity'] <= $item['reorder_level'] ? 'text-warning-fg font-bold' : 'text-ink' ?>">
        <?= fmt_qty($item['quantity']) ?>
      </td>
      <?php if ($canMoney): ?><td class="px-4 py-3 text-right mono text-ink-2"><?= money($item['cost_price']) ?></td>
      <td class="px-4 py-3 text-right mono font-semibold text-ink"><?= money($item['inventory_value']) ?></td><?php endif; ?>
      <td class="px-4 py-3"><?= ui_badge($item['stock_status'], $tone) ?></td>
      <td class="px-4 py-3 text-right whitespace-nowrap">
        <button type="button" @click="openAdjust(<?= (int)$item['product_id'] ?>, <?= htmlspecialchars(json_encode($item['name']), ENT_QUOTES) ?>, <?= htmlspecialchars(json_encode(fmt_qty($item['quantity'], false)), ENT_QUOTES) ?>)"
                class="text-primary-strong hover:text-primary text-xs font-semibold mr-3">Adjust</button>
        <a href="?movements=<?= (int)$item['product_id'] ?>"
           class="inline-block px-3 py-1.5 bg-surface-2 hover:bg-surface-3 text-ink-2 rounded-lg text-xs font-semibold">History</a>
        <?php if ($showPurchases): ?>
        <a href="?purchases=<?= (int)$item['product_id'] ?>"
           class="inline-block px-3 py-1.5 bg-surface-2 hover:bg-surface-3 text-ink-2 rounded-lg text-xs font-semibold ml-2">Purchases</a>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; endif; ?>
  <?= ui_table_close() ?>
  <?php if ($pg['totalPages'] > 1): ?>
  <div class="mt-4"><?= paginationHtml($pg, $baseUrl) ?></div>
  <?php endif; ?>

  <!-- Adjust modal (Alpine, no inline handlers) -->
  <div x-show="adjust.open" x-cloak class="fixed inset-0 z-50 flex items-center justify-center p-4"
       style="background:var(--overlay)" @keydown.escape.window="adjust.open=false">
    <div class="bg-surface rounded-2xl p-6 w-full max-w-sm shadow-lg border border-line" @click.outside="adjust.open=false">
      <h3 class="font-bold text-ink mb-4">Adjust inventory</h3>
      <form method="POST" class="space-y-4">
        <?= CSRF::field() ?>
        <input type="hidden" name="product_id" :value="adjust.id">
        <p class="text-sm text-ink-2">Product: <strong class="text-ink" x-text="adjust.name"></strong></p>
        <?php $adjLocs = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : []; if (count($adjLocs) > 1 || (Permission::allowedLocationIds() !== null && $adjLocs)): ?>
        <?= ui_field(
              '<select name="location_id" x-model="adjust.loc" @change="loadStock()" class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">'
              . (Permission::allowedLocationIds() === null ? '<option value="">Main location (default)</option>' : '')
              . implode('', array_map(fn($l) => ($l['is_main'] && Permission::allowedLocationIds() === null) ? '' : '<option value="' . (int)$l['id'] . '">' . e($l['name']) . '</option>', $adjLocs))
              . '</select>',
              ['label' => 'Location', 'hint' => 'Where the stock was added or removed.']
        ) ?>
        <?php endif; ?>
        <p class="text-sm text-ink-2">Stock now: <strong class="text-ink mono" x-text="adjust.current"></strong></p>
        <input type="hidden" name="seen" :value="adjust.current">
        <?= ui_field(
              '<input type="number" name="count" x-model="adjust.qty" step="0.0001" min="0" required x-ref="adjQty" class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink mono">',
              ['label' => 'New stock quantity', 'hint' => 'Type what you have now. Sales made meanwhile are kept.']
        ) ?>
        <p class="text-sm" :class="changeClass()"
           x-text="changeText()"></p>
        <?= ui_field(
              '<input type="text" name="note" required maxlength="500" placeholder="Explain this adjustment" class="w-full px-3 py-2 border border-line rounded-lg text-sm bg-surface text-ink">',
              ['label' => 'Reason / note', 'required' => true]
        ) ?>
        <div class="flex gap-2">
          <?= ui_btn('Save adjustment', ['type' => 'submit', 'variant' => 'primary', 'class' => 'flex-1 justify-center', 'attrs' => ':disabled="noChange()"']) ?>
          <button type="button" @click="adjust.open=false" class="px-4 py-2 border border-line rounded-lg text-sm font-semibold text-ink-2 hover:bg-surface-2">Cancel</button>
        </div>
      </form>
    </div>
  </div>
</div>

<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Inventory', 'content' => $content]);
