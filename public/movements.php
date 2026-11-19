<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$tenantId = Tenant::id();
$cats     = InventoryModel::CATEGORIES;
$cat      = isset($cats[$_GET['cat'] ?? '']) ? $_GET['cat'] : '';
$filters  = [
    'product_id' => Sanitize::int($_GET['product_id'] ?? 0),
    'category'   => $cat,
    'type'       => $_GET['type'] ?? '',
    'from'       => Sanitize::date($_GET['from'] ?? '') ?? date('Y-m-d', strtotime('-7 days')),
    'to'         => Sanitize::date($_GET['to'] ?? '') ?? date('Y-m-d'),
];
$showLoc = class_exists('Tier') && Tier::feature('locations');

if (isset($_GET['export'])) {
    $rows = [];
    $page = 1;
    do {
        $res  = InventoryModel::allMovements($tenantId, $filters, $page);
        $rows = array_merge($rows, $res['data']);
        $page++;
    } while ($page <= $res['pagination']['totalPages']);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="stock_changes_' . $filters['from'] . '_' . $filters['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    csv_put($out, ['Date/Time', 'Product', 'Unit', 'Category', 'Type', 'Change', 'Balance after', 'Reference', 'Done by', 'Location', 'Notes']);
    foreach ($rows as $r) {
        [$refLabel] = InventoryModel::referenceOf($r['reference_type'] ?? null, $r['reference_id'] ? (int)$r['reference_id'] : null);
        csv_put($out, [
            $r['created_at'], $r['product_name'], $r['unit'],
            $cats[InventoryModel::categoryOf($r['movement_type'])]['label'], InventoryModel::typeLabel($r['movement_type']),
            $r['quantity'], $r['balance_after'] ?? '', $refLabel, $r['done_by'] ?? '', $r['location_name'] ?? ($showLoc ? 'Main' : ''), $r['notes'],
        ]);
    }
    fclose($out);
    exit;
}

$page     = max(1, (int)($_GET['page'] ?? 1));
$result   = InventoryModel::allMovements($tenantId, $filters, $page);
$moves    = $result['data'];
$pg       = $result['pagination'];
$summary  = InventoryModel::categorySummary($tenantId, $filters);
$allCount = array_sum(array_column($summary, 'count'));
$products = ProductModel::allActive();
$keep     = ['product_id' => $filters['product_id'], 'from' => $filters['from'], 'to' => $filters['to']];
$link     = fn(array $extra = []) => BASE_URL . '/movements.php?' . http_build_query(array_filter($keep + $extra, fn($v) => $v !== '' && $v !== 0 && $v !== null));
$baseUrl  = $link(['cat' => $cat, 'type' => $filters['type']]);
$qty      = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');
$typesIn  = $cat ? $cats[$cat]['types'] : array_merge(...array_column($cats, 'types'));

ob_start();
require FRONTEND_PATH . '/pages/stock/movements.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Stock changes', 'content' => $content]);
