<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$canMoney = Permission::can('financials.view');
$canSell  = Permission::can('sales.record');
$canSales = Permission::can('sales.view_all');

$todayRevenue  = SaleModel::todayRevenue();
$todayExpenses = ExpenseModel::todayTotal();
$todayNet      = SaleModel::todayGrossProfit() - $todayExpenses;
$todayCount    = (int)SaleModel::all(['from' => date('Y-m-d'), 'to' => date('Y-m-d'), 'status' => 'completed'])['pagination']['total'];

$salesBy   = array_column(SaleModel::trend(60), null, 'date');
$expenseBy = array_column(ExpenseModel::trend(60), 'amount', 'date');

$days = [];
for ($i = 59; $i >= 0; $i--) $days[] = date('Y-m-d', strtotime("-{$i} days"));
$series = ['sales' => [], 'profit' => [], 'expenses' => []];
foreach ($days as $d) {
    $series['sales'][]    = (int)($salesBy[$d]['revenue'] ?? 0);
    $series['profit'][]   = (int)($salesBy[$d]['gross_profit'] ?? 0);
    $series['expenses'][] = (int)($expenseBy[$d] ?? 0);
}
$month = [];
foreach ($series as $k => $v) {
    $now  = array_slice($v, 30);
    $prev = array_sum(array_slice($v, 0, 30));
    $sum  = array_sum($now);
    $month[$k] = ['points' => $now, 'total' => $sum, 'change' => $prev > 0 ? ($sum - $prev) / $prev * 100 : null];
}
if (!$canMoney) unset($month['profit']);

$totalProducts = (int)InventoryModel::totalProducts();
$stockValue    = $canMoney ? InventoryModel::totalValue() : null;
$lowStock      = InventoryModel::lowStockProducts();
$outCount      = count(array_filter($lowStock, fn($p) => (float)$p['quantity'] <= 0));
$lowCount      = count($lowStock) - $outCount;
$okCount       = max(0, $totalProducts - count($lowStock));

$recentSales = $canSales ? array_slice(SaleModel::all([], 1)['data'], 0, 6) : [];

$chart = [
    'labels'   => array_map(fn($d) => date('d M', strtotime($d)), array_slice($days, 30)),
    'sales'    => array_map(fn($v) => $v / 100, $month['sales']['points']),
    'expenses' => array_map(fn($v) => $v / 100, $month['expenses']['points']),
    'profit'   => $canMoney ? array_map(fn($v) => $v / 100, $month['profit']['points']) : null,
    'symbol'   => html_entity_decode(CURRENCY_SYMBOL, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
];

$hour  = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$uname = Auth::user()['username'] ?? '';
$crmUrl = (class_exists('Crm') && Crm::tenantEnabled() && Crm::crmUrl() && Permission::can('crm.view')) ? Crm::crmUrl() . '/index.php' : null;

ob_start();
require __DIR__ . '/../frontend/pages/dashboard.php';
$content = ob_get_clean();
renderView('_dummy', ['pageTitle' => 'Dashboard', 'content' => $content]);
