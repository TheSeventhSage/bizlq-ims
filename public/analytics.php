<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
Plan::requirePro(); // Pro-only analytics (FR-PLAN-02)

$tenantId = Tenant::id();

// ── Date range resolution ────────────────────────────────────────────────────────
$range = $_GET['range'] ?? 'last30';
switch ($range) {
    case 'last7':      $from = date('Y-m-d', strtotime('-6 days'));  $to = date('Y-m-d'); break;
    case 'last90':     $from = date('Y-m-d', strtotime('-89 days')); $to = date('Y-m-d'); break;
    case 'this_month': $from = date('Y-m-01');                       $to = date('Y-m-d'); break;
    case 'last_month': $from = date('Y-m-01', strtotime('first day of last month'));
                       $to   = date('Y-m-t', strtotime('last day of last month')); break;
    case 'custom':     $from = Sanitize::date($_GET['from'] ?? '') ?? date('Y-m-d', strtotime('-29 days'));
                       $to   = Sanitize::date($_GET['to'] ?? '')   ?? date('Y-m-d'); break;
    case 'last30':
    default:           $range = 'last30'; $from = date('Y-m-d', strtotime('-29 days')); $to = date('Y-m-d'); break;
}

// ── Section data ─────────────────────────────────────────────────────────────────
$performers = AnalyticsModel::performers($tenantId, $from, $to);
$top5       = array_slice($performers, 0, 5);
$lowest5    = AnalyticsModel::lowestPerformers($tenantId, $from, $to);
$top10      = array_slice($performers, 0, 10);
$deadStock  = AnalyticsModel::deadStock($tenantId, $from, $to);
$deadValue  = (int)array_sum(array_column($deadStock, 'tied_up_value'));
$categories = AnalyticsModel::categoryBreakdown($tenantId, $from, $to);

// Period-over-period comparison
$days      = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
$priorTo   = date('Y-m-d', strtotime($from) - 86400);
$priorFrom = date('Y-m-d', strtotime($priorTo) - ($days - 1) * 86400);
$cur       = FinancialModel::pnl($from, $to, $tenantId);
$prev      = FinancialModel::pnl($priorFrom, $priorTo, $tenantId);
$curExp    = $cur['totalExpenses'];  $prevExp = $prev['totalExpenses'];
$metrics = [
    ['Revenue',      $cur['revenue'],      $prev['revenue']],
    ['Cost of goods', $cur['cogs'],        $prev['cogs']],
    ['Gross Profit', $cur['grossProfit'],  $prev['grossProfit']],
    ['Expenses',     $curExp,              $prevExp],
    ['Net Profit',   $cur['netProfit'],    $prev['netProfit']],
];

$chartCatLabels = json_encode(array_column($categories, 'category'));
$chartCatData   = json_encode(array_map(fn($c) => ((int)$c['revenue']) / 100, $categories));  // chart axes are naira
$chartTopLabels = json_encode(array_column($top10, 'name'));
$chartTopData   = json_encode(array_map(fn($p) => ((int)$p['total_revenue']) / 100, $top10));

$ranges = ['last7'=>'Last 7 days','last30'=>'Last 30 days','last90'=>'Last 90 days','this_month'=>'This month','last_month'=>'Last month','custom'=>'Custom'];

ob_start();
require FRONTEND_PATH . '/pages/money/analytics.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Analytics', 'content' => $content]);
