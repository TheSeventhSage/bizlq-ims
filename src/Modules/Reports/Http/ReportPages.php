<?php
declare(strict_types=1);

namespace Ims\Modules\Reports\Http;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// Money and audit reports that only read.
final class ReportPages
{
    use Page;

    public function vat(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('tax')) return $this->to('index.php', 'error', 'Tax reporting is an Enterprise feature.');
        $from = \Sanitize::date($this->q($req, 'from')) ?: substr($ctx->today(), 0, 8) . '01';
        $to = \Sanitize::date($this->q($req, 'to')) ?: $ctx->today();
        $rep = \TaxModel::vatReport($from, $to);
        return $this->page('money/vat_report', compact('from', 'to', 'rep'), 'VAT report');
    }

    public function financial(Request $req, Context $ctx): Response
    {
        $today = $ctx->today();
        $from = \Sanitize::date($this->q($req, 'from', substr($today, 0, 8) . '01')) ?? substr($today, 0, 8) . '01';
        $to = \Sanitize::date($this->q($req, 'to', $today)) ?? $today;
        if (isset($req->query['export'])) {
            return Response::html(\FinancialModel::exportCsv($from, $to))
                ->withHeader('Content-Type', 'text/csv')
                ->withHeader('Content-Disposition', 'attachment; filename="pnl_' . $from . '_' . $to . '.csv"');
        }
        $pnl = \FinancialModel::pnl($from, $to);
        $dailyDate = \Sanitize::date($this->q($req, 'daily', $today)) ?? $today;
        $daily = \FinancialModel::dailySummary($dailyDate);
        $canSales = $ctx->can('sales.record') || $ctx->can('sales.view_all');
        return $this->page('money/financial', compact('from', 'to', 'pnl', 'dailyDate', 'daily', 'canSales'), 'Profit and loss');
    }

    public function analytics(Request $req, Context $ctx): Response
    {
        if (!\Plan::isPro()) return $this->to('upgrade.php');
        $tenantId = $ctx->requireBusiness();
        $now = $ctx->now();
        $day = fn(string $mod) => $now->modify($mod)->format('Y-m-d');
        $today = $ctx->today();
        $range = $this->q($req, 'range', 'last30');
        switch ($range) {
            case 'last7':      $from = $day('-6 days'); $to = $today; break;
            case 'last90':     $from = $day('-89 days'); $to = $today; break;
            case 'this_month': $from = $now->format('Y-m-01'); $to = $today; break;
            case 'last_month': $from = $now->modify('first day of last month')->format('Y-m-01'); $to = $now->modify('last day of last month')->format('Y-m-t'); break;
            case 'custom':     $from = \Sanitize::date($this->q($req, 'from')) ?? $day('-29 days'); $to = \Sanitize::date($this->q($req, 'to')) ?? $today; break;
            default:           $range = 'last30'; $from = $day('-29 days'); $to = $today; break;
        }
        $performers = \AnalyticsModel::performers($tenantId, $from, $to);
        $top5 = array_slice($performers, 0, 5);
        $lowest5 = \AnalyticsModel::lowestPerformers($tenantId, $from, $to);
        $top10 = array_slice($performers, 0, 10);
        $deadStock = \AnalyticsModel::deadStock($tenantId, $from, $to);
        $deadValue = (int)array_sum(array_column($deadStock, 'tied_up_value'));
        $categories = \AnalyticsModel::categoryBreakdown($tenantId, $from, $to);
        // The same number of days just before the range.
        $f = new \DateTimeImmutable($from);
        $days = (int)$f->diff(new \DateTimeImmutable($to))->days + 1;
        $priorTo = $f->modify('-1 day')->format('Y-m-d');
        $priorFrom = $f->modify("-{$days} days")->format('Y-m-d');
        $cur = \FinancialModel::pnl($from, $to, $tenantId);
        $prev = \FinancialModel::pnl($priorFrom, $priorTo, $tenantId);
        $curExp = $cur['totalExpenses']; $prevExp = $prev['totalExpenses'];
        $metrics = [
            ['Revenue', $cur['revenue'], $prev['revenue']],
            ['Cost of goods', $cur['cogs'], $prev['cogs']],
            ['Gross Profit', $cur['grossProfit'], $prev['grossProfit']],
            ['Expenses', $curExp, $prevExp],
            ['Net Profit', $cur['netProfit'], $prev['netProfit']],
        ];
        $chartCatLabels = json_encode(array_column($categories, 'category'));
        $chartCatData = json_encode(array_map(fn($c) => ((int)$c['revenue']) / 100, $categories));
        $chartTopLabels = json_encode(array_column($top10, 'name'));
        $chartTopData = json_encode(array_map(fn($p) => ((int)$p['total_revenue']) / 100, $top10));
        $ranges = ['last7' => 'Last 7 days', 'last30' => 'Last 30 days', 'last90' => 'Last 90 days', 'this_month' => 'This month', 'last_month' => 'Last month', 'custom' => 'Custom'];
        unset($req, $ctx, $now, $day, $f);
        return $this->page('money/analytics', get_defined_vars(), 'Analytics');
    }

    public function lifecycle(Request $req, Context $ctx): Response
    {
        if (!\Plan::isPro()) return $this->to('upgrade.php');
        $tenantId = $ctx->requireBusiness();
        $productId = \Sanitize::int($this->q($req, 'product_id', '0'));
        $products = \ProductModel::allActive();
        if (!$productId) return $this->page('stock/lifecycle_pick', compact('products', 'productId'), 'Product lifecycle');
        $product = \ProductModel::find($productId);
        if (!$product) $this->notFound();
        $sum = \ProductLifecycleModel::summary($tenantId, $productId, $product['created_at']);
        $tlPage = max(1, (int)$this->q($req, 'p', '1'));
        $timeline = \ProductLifecycleModel::dailyTimeline($tenantId, $productId, $tlPage);
        $tlBase = BASE_URL . '/product_lifecycle.php?product_id=' . $productId;
        $margin = ($product['cost_price'] > 0) ? round(($product['selling_price'] - $product['cost_price']) / $product['cost_price'] * 100, 1) : 0;
        $moves = \InventoryModel::movements($productId, [], 1);
        unset($req, $ctx);
        return $this->page('stock/lifecycle', get_defined_vars(), 'Product lifecycle - ' . $product['name']);
    }

    // Five read-only tables, each with a CSV export.
    public function holding(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $periods = ['30' => 'Last 30 days', '90' => 'Last 90 days', '365' => 'Last 12 months'];
        $period = isset($periods[$this->q($req, 'days')]) ? $this->q($req, 'days') : '30';
        $to = $ctx->today();
        $from = $ctx->now()->modify('-' . ((int)$period - 1) . ' days')->format('Y-m-d');
        $rate = (int)\Ims\Modules\Settings\SettingsService::valueOf($tid, 'stock.carrying_rate');
        $h = \Ims\Modules\Reports\Holding::report($tid, $from, $to, $rate);
        $canSettings = $ctx->can('settings.manage');
        return $this->page('money/holding_cost', compact('periods', 'period', 'from', 'to', 'rate', 'h', 'canSettings'), 'Holding cost');
    }

    public function reports(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        $today = $ctx->today();
        $report = $this->q($req, 'report', 'inventory');
        if (!in_array($report, ['inventory', 'sales', 'expenses', 'movements', 'reconciliation'], true)) $report = 'inventory';
        $from = \Sanitize::date($this->q($req, 'from')) ?? substr($today, 0, 8) . '01';
        $to = \Sanitize::date($this->q($req, 'to')) ?? $today;
        $export = isset($req->query['export']);
        $reconcDate = null;
        $m = fn($v) => \Money::input((int)$v);
        switch ($report) {
            case 'inventory':
                $title = 'Inventory Report';
                $data = Database::fetchAll(
                    "SELECT p.name, c.name AS category, p.unit, p.cost_price, p.selling_price, COALESCE(i.quantity,0) AS quantity,
                            ROUND(COALESCE(i.quantity,0) * p.cost_price) AS inventory_value,
                            CASE WHEN COALESCE(i.quantity,0)=0 THEN 'Out of Stock' WHEN COALESCE(i.quantity,0)<=p.reorder_level THEN 'Low' ELSE 'OK' END AS stock_status
                       FROM products p LEFT JOIN categories c ON c.id=p.category_id LEFT JOIN inventory i ON i.product_id=p.id
                      WHERE p.is_deleted=0 AND p.tenant_id=? ORDER BY p.name", [$tid]);
                if ($export) return Response::csv('inventory_report.csv', ['Product', 'Category', 'Unit', 'Cost Price', 'Selling Price', 'Quantity', 'Inventory Value', 'Status'],
                    array_map(fn($r) => [$r['name'], $r['category'], $r['unit'], $m($r['cost_price']), $m($r['selling_price']), $r['quantity'], $m($r['inventory_value']), $r['stock_status']], $data), false);
                break;
            case 'sales':
                $title = 'Sales Report';
                if ($export) return Response::csv("sales_report_{$from}_{$to}.csv", ['Sale #', 'Date', 'Products', 'Revenue', 'COGS', 'Gross Profit', 'Status'], $this->salesRows($tid, $from, $to), false);
                // The page shows the latest 500; the CSV has them all.
                $data = Database::fetchAll(self::SALES_SQL . ' ORDER BY s.sale_date DESC, s.id DESC LIMIT 500', [$tid, $from, $to, $tid]);
                $names = self::productNames(array_column($data, 'id'));
                foreach ($data as &$row) $row['products'] = $names[(int)$row['id']] ?? '';
                unset($row);
                break;
            case 'expenses':
                $title = 'Expense Report';
                $data = Database::fetchAll('SELECT expense_date, category, amount, description FROM expenses WHERE expense_date BETWEEN ? AND ? AND tenant_id=? ORDER BY expense_date DESC', [$from, $to, $tid]);
                if ($export) return Response::csv("expenses_report_{$from}_{$to}.csv", ['Date', 'Category', 'Amount', 'Description'],
                    array_map(fn($r) => [$r['expense_date'], \ExpenseModel::label((string)$r['category']), $m($r['amount']), $r['description']], $data), false);
                break;
            case 'movements':
                $title = 'Stock Movement Report';
                $data = Database::fetchAll(
                    "SELECT sm.created_at, p.name AS product, sm.movement_type, sm.quantity, sm.notes FROM stock_movements sm JOIN products p ON p.id=sm.product_id
                      WHERE sm.created_at >= TIMESTAMP(?) AND sm.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND sm.tenant_id=? ORDER BY sm.created_at DESC", [$from, $to, $tid]);
                if ($export) return Response::csv("movements_report_{$from}_{$to}.csv", ['Date/Time', 'Product', 'Type', 'Quantity', 'Notes'],
                    array_map(fn($r) => [$r['created_at'], $r['product'], $r['movement_type'], $r['quantity'], $r['notes']], $data), false);
                break;
            default:
                $title = 'Opening/Closing Reconciliation';
                $reconcDate = \Sanitize::date($this->q($req, 'date')) ?? $today;
                $data = \ClosingStockModel::reconciliationReport($reconcDate);
                if ($export) return Response::csv("reconciliation_{$reconcDate}.csv", ['Product', 'Unit', 'Opening Qty', 'Expected Closing', 'Actual Closing', 'Variance', 'Notes'],
                    array_map(fn($r) => [$r['name'], $r['unit'], $r['opening_qty'], $r['expected_qty'], $r['closing_qty'], $r['variance'], $r['notes']], $data), false);
        }
        return $this->page('money/reports_' . $report, compact('report', 'from', 'to', 'reconcDate', 'data', 'title'), $title);
    }

    private const SALES_SQL = "SELECT s.id, s.sale_date, s.revenue - COALESCE(rt.net, 0) AS revenue, s.cogs - COALESCE(rt.cogs, 0) AS cogs,
                (s.revenue - COALESCE(rt.net, 0)) - (s.cogs - COALESCE(rt.cogs, 0)) AS gross_profit, s.status
           FROM sales s
           LEFT JOIN (SELECT sale_id, SUM(refund_net) AS net, SUM(cogs_restored) AS cogs FROM `returns` WHERE tenant_id = ? GROUP BY sale_id) rt ON rt.sale_id = s.id
          WHERE s.sale_date BETWEEN ? AND ? AND s.tenant_id = ?";

    // Every sale in the range, a thousand at a time.
    private function salesRows(int $tid, string $from, string $to): \Generator
    {
        $last = PHP_INT_MAX;
        while ($chunk = Database::fetchAll(self::SALES_SQL . ' AND s.id < ? ORDER BY s.id DESC LIMIT 1000', [$tid, $from, $to, $tid, $last])) {
            $names = self::productNames(array_column($chunk, 'id'));
            foreach ($chunk as $r) yield [$r['id'], $r['sale_date'], $names[(int)$r['id']] ?? '', \Money::input((int)$r['revenue']), \Money::input((int)$r['cogs']), \Money::input((int)$r['gross_profit']), $r['status']];
            $last = (int)end($chunk)['id'];
            flush();
        }
    }

    private static function productNames(array $ids): array
    {
        if (!$ids) return [];
        $out = [];
        foreach (Database::fetchAll('SELECT si.sale_id, p.name FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY p.name') as $r) $out[(int)$r['sale_id']][] = $r['name'];
        return array_map(fn($n) => implode(', ', $n), $out);
    }

    public function export(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Exports are an Enterprise feature.');
        $type = $this->q($req, 'type');
        $from = \Sanitize::date($this->q($req, 'from')) ?: substr($ctx->today(), 0, 8) . '01';
        $to = \Sanitize::date($this->q($req, 'to')) ?: $ctx->today();
        $tid = $ctx->requireBusiness();
        if (!in_array($type, ['pl', 'vat', 'ledger'], true)) return $this->page('money/export', compact('type', 'from', 'to'), 'Exports');
        \AuditModel::log('export.' . $type, 'report', null, null, ['from' => $from, 'to' => $to], $tid);
        $rows = [];
        $m = fn(int $k) => \Money::input($k);
        if ($type === 'pl') {
            $sum = fn(string $t) => (int)\Database::fetchValue('SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id=? AND type=? AND ledger_date BETWEEN ? AND ?', [$tid, $t, $from, $to]);
            [$revenue, $cogs, $expense] = [$sum('revenue'), $sum('cogs'), $sum('expense')];
            $rows = [['Profit & Loss', "{$from} to {$to}"], [], ['Line', 'Amount'], ['Revenue (net of tax)', $m($revenue)], ['Cost of goods sold', $m(-$cogs)],
                     ['Gross profit', $m($revenue - $cogs)], ['Operating expenses', $m(-$expense)], ['Net profit', $m($revenue - $cogs - $expense)]];
        } elseif ($type === 'vat') {
            $v = \TaxModel::vatReport($from, $to, $tid);
            $rows = [['VAT Return', "{$from} to {$to}"], [], ['Line', 'Net', 'Tax'],
                     ['Output tax (sales)', $m((int)($v['sales_net'] ?? 0)), $m((int)($v['output_tax'] ?? 0))],
                     ['Less returns', $m(-(int)($v['returns_net'] ?? 0)), $m(-(int)($v['returns_tax'] ?? 0))],
                     ['Input tax (purchases)', $m((int)($v['purchases_net'] ?? 0)), $m((int)($v['input_tax'] ?? 0))],
                     ['Net VAT payable', '', $m((int)($v['net_payable'] ?? 0))]];
        } else {
            $rows[] = ['Date', 'Type', 'Amount', 'Reference', 'Description'];
            foreach (\Database::fetchAll('SELECT ledger_date, type, amount, reference_type, reference_id, description FROM financial_ledger
                                          WHERE tenant_id=? AND ledger_date BETWEEN ? AND ? ORDER BY ledger_date, id', [$tid, $from, $to]) as $r) {
                $rows[] = [$r['ledger_date'], $r['type'], $m((int)$r['amount']), trim(($r['reference_type'] ?? '') . ' ' . ($r['reference_id'] ?? '')), $r['description']];
            }
        }
        return Response::html(implode('', array_map(fn($r) => \Bizlq\Core\Csv::line($r), $rows)))
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="bizlq_' . $type . '_' . $from . '_to_' . $to . '.csv"');
    }

    public function audit(Request $req, Context $ctx): Response
    {
        if (!$ctx->feature('audit')) return $this->to('index.php', 'error', 'The audit log is an Enterprise feature.');
        $filters = [
            'category' => $this->q($req, 'category'),
            'kind' => $this->q($req, 'kind'),
            'action' => $this->q($req, 'action'),
            'entity_type' => $this->q($req, 'entity'),
            'entity_id' => (int)$this->q($req, 'entity_id', '0') ?: '',
            'actor_id' => (int)$this->q($req, 'actor_id', '0') ?: '',
            'from' => \Sanitize::date($this->q($req, 'from')) ?: '',
            'to' => \Sanitize::date($this->q($req, 'to')) ?: '',
            'q' => $this->q($req, 'q'),
        ];
        $result = \AuditModel::all($filters, max(1, (int)$this->q($req, 'page', '1')));
        $actions = \AuditModel::actions();
        $categories = \AuditModel::categories();
        $actors = \AuditModel::actors();
        $baseUrl = BASE_URL . '/audit_log.php?' . http_build_query(array_filter($filters, fn($v) => $v !== '' && $v !== 0));
        $active = (bool)array_filter($filters, fn($v) => $v !== '' && $v !== 0);
        return $this->page('admin/audit', compact('filters', 'result', 'actions', 'categories', 'actors', 'baseUrl', 'active'), 'Audit Log');
    }
}
