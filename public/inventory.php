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

    ob_start();
    require FRONTEND_PATH . '/pages/stock/inventory_changes.php';
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Stock changes', 'content' => $content]);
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

    ob_start();
    require FRONTEND_PATH . '/pages/stock/inventory_purchases.php';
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

ob_start();
require FRONTEND_PATH . '/pages/stock/inventory_list.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Stock', 'content' => $content]);
