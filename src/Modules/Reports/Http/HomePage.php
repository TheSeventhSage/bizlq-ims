<?php
declare(strict_types=1);

namespace Ims\Modules\Reports\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// The dashboard: today's figures, a 30-day chart, stock health.
final class HomePage
{
    use Page;

    public function show(Request $req, Context $ctx): Response
    {
        $ctx->requireBusiness();
        $canMoney = $ctx->can('financials.view');
        $canSell = $ctx->can('sales.record');
        $canSales = $ctx->can('sales.view_all');
        $now = $ctx->now();
        $day = $ctx->today();

        $todayRevenue = \SaleModel::todayRevenue();
        $todayExpenses = \ExpenseModel::todayTotal();
        $todayNet = \SaleModel::todayGrossProfit() - $todayExpenses;
        $todayCount = (int)\SaleModel::all(['from' => $day, 'to' => $day, 'status' => 'completed'])['pagination']['total'];

        $salesBy = array_column(\SaleModel::trend(60), null, 'date');
        $expenseBy = array_column(\ExpenseModel::trend(60), 'amount', 'date');
        $days = [];
        for ($i = 59; $i >= 0; $i--) $days[] = $now->modify("-{$i} days")->format('Y-m-d');
        $series = ['sales' => [], 'profit' => [], 'expenses' => []];
        foreach ($days as $d) {
            $series['sales'][] = (int)($salesBy[$d]['revenue'] ?? 0);
            $series['profit'][] = (int)($salesBy[$d]['gross_profit'] ?? 0);
            $series['expenses'][] = (int)($expenseBy[$d] ?? 0);
        }
        $month = [];
        foreach ($series as $k => $v) {
            $cur = array_slice($v, 30);
            $prev = array_sum(array_slice($v, 0, 30));
            $sum = array_sum($cur);
            $month[$k] = ['points' => $cur, 'total' => $sum, 'change' => $prev > 0 ? ($sum - $prev) / $prev * 100 : null];
        }
        if (!$canMoney) unset($month['profit']);

        $totalProducts = (int)\InventoryModel::totalProducts();
        $stockValue = $canMoney ? \InventoryModel::totalValue() : null;
        $lowStock = \InventoryModel::lowStockProducts();
        $outCount = count(array_filter($lowStock, fn($p) => (float)$p['quantity'] <= 0));
        $lowCount = count($lowStock) - $outCount;
        $okCount = max(0, $totalProducts - count($lowStock));
        $recentSales = $canSales ? array_slice(\SaleModel::all([], 1)['data'], 0, 6) : [];

        $chart = [
            'labels' => array_map(fn($d) => (new \DateTimeImmutable($d))->format('d M'), array_slice($days, 30)),
            'sales' => array_map(fn($v) => $v / 100, $month['sales']['points']),
            'expenses' => array_map(fn($v) => $v / 100, $month['expenses']['points']),
            'profit' => $canMoney ? array_map(fn($v) => $v / 100, $month['profit']['points']) : null,
            'symbol' => html_entity_decode(CURRENCY_SYMBOL, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ];
        $hour = (int)$now->format('G');
        $greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
        $dateLine = $now->format('l, j F Y');
        $uname = (string)($ctx->user['username'] ?? '');
        $crmUrl = (class_exists('Crm') && \Crm::tenantEnabled() && \Crm::crmUrl() && $ctx->can('crm.view')) ? \Crm::crmUrl() . '/index.php' : null;

        return $this->page('dashboard', compact('canMoney', 'canSell', 'canSales', 'todayRevenue', 'todayExpenses', 'todayNet', 'todayCount', 'month',
            'totalProducts', 'stockValue', 'lowStock', 'outCount', 'lowCount', 'okCount', 'recentSales', 'chart', 'greet', 'dateLine', 'uname', 'crmUrl'), 'Dashboard');
    }
}
