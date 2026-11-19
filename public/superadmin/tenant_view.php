<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Views/view_helper.php';
SuperAdminAuth::start();
SuperAdminAuth::require();

$id   = (int)($_GET['id'] ?? 0);
$page = $_GET['page'] ?? 'dashboard';
$allowedPages = ['dashboard','products','sales','inventory','expenses','financial'];
if (!in_array($page, $allowedPages, true)) $page = 'dashboard';

$tenant = $id ? TenantModel::find($id) : null;
if (!$tenant) {
    http_response_code(404);
    ob_start();
    require FRONTEND_PATH . '/pages/superadmin/not_found.php';
    renderSuperAdmin('', ['pageTitle' => 'Not found', 'content' => ob_get_clean()]);
    exit;
}

// FR-SA-06: log every read-only tenant-data view, noting which page.
SuperAdminAuth::log('view_tenant_data', $id, "Viewed {$page}");

$tid     = (int)$tenant['id'];
$pager   = max(1, (int)($_GET['p'] ?? 1));
$baseUrl = BASE_URL . '/superadmin/tenant_view.php?id=' . $tid . '&page=' . $page;

switch ($page) {
    case 'dashboard':
        $totalProducts = InventoryModel::totalProducts($tid);
        $invValue      = InventoryModel::totalValue($tid);
        $todayRev      = SaleModel::todayRevenue($tid);
        $todayExp      = ExpenseModel::todayTotal($tid);
        $todayGp       = SaleModel::todayGrossProfit($tid);
        $lowStock      = InventoryModel::lowStockProducts($tid);
        break;

    case 'products':
        $res  = ProductModel::all([], $pager, $tid);
        $rows = $res['data']; $pg = $res['pagination'];
        break;

    case 'sales':
        $res  = SaleModel::all([], $pager, $tid);
        $rows = $res['data']; $pg = $res['pagination'];
        break;

    case 'inventory':
        $res  = InventoryModel::all($pager, $tid);
        $rows = $res['data']; $pg = $res['pagination'];
        break;

    case 'expenses':
        $res  = ExpenseModel::all([], $pager, $tid);
        $rows = $res['data']; $pg = $res['pagination'];
        break;

    case 'financial':
        $from = date('Y-m-01'); $to = date('Y-m-d');
        $pnl  = FinancialModel::pnl($from, $to, $tid);
        break;
}

ob_start();
require FRONTEND_PATH . '/pages/superadmin/tenant_view.php';
$content = ob_get_clean();
renderSuperAdmin('', [
    'pageTitle' => $tenant['business_name'] . ' - ' . ucfirst($page),
    'content'   => $content,
    'banner'    => 'Viewing ' . $tenant['business_name'],
]);
