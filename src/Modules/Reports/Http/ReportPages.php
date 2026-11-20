<?php
declare(strict_types=1);

namespace Ims\Modules\Reports\Http;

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
