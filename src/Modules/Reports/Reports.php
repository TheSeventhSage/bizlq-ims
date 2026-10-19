<?php
declare(strict_types=1);

namespace Ims\Modules\Reports;

use Bizlq\Core\Database;

// Money totals come from the ledger; breakdowns come from the lines.
final class Reports
{
    /** @return array{revenue:int, cogs:int, expenses:int} */
    public static function totals(int $tid, string $from, string $to, ?int $locationId = null): array
    {
        $loc = $locationId ? ' AND location_id = ?' : '';
        $rows = Database::fetchAll("SELECT type, COALESCE(SUM(amount), 0) AS t FROM financial_ledger WHERE tenant_id = ? AND ledger_date BETWEEN ? AND ?{$loc} GROUP BY type",
            $locationId ? [$tid, $from, $to, $locationId] : [$tid, $from, $to]);
        $by = array_column($rows, 't', 'type');
        return ['revenue' => (int)($by['revenue'] ?? 0), 'cogs' => (int)($by['cogs'] ?? 0), 'expenses' => (int)($by['expense'] ?? 0)];
    }

    /** @return list<array{product_id:int, name:string, revenue:int, cogs:int, tax:int, quantity:string}> sale lines minus return lines */
    public static function byProduct(int $tid, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT x.product_id, p.name, SUM(x.revenue) AS revenue, SUM(x.cogs) AS cogs, SUM(x.tax) AS tax, SUM(x.qty) AS quantity FROM (
                SELECT si.product_id, si.line_revenue AS revenue, si.line_cogs AS cogs, si.tax_amount AS tax, si.quantity AS qty
                  FROM sale_items si JOIN sales s ON s.id = si.sale_id
                 WHERE s.tenant_id = ? AND s.status = 'completed' AND s.sale_date BETWEEN ? AND ?
                UNION ALL
                SELECT rl.product_id, -rl.line_net, -rl.line_cogs, -rl.tax_amount, -rl.quantity
                  FROM return_lines rl JOIN `returns` r ON r.id = rl.return_id
                 WHERE r.tenant_id = ? AND r.return_date BETWEEN ? AND ?) x
             JOIN products p ON p.id = x.product_id GROUP BY x.product_id, p.name ORDER BY revenue DESC",
            [$tid, $from, $to, $tid, $from, $to]);
    }

    /** The invariant: the line breakdown adds up to the ledger. @return array{ok:bool, ledger:array, lines:array} */
    public static function reconcile(int $tid, string $from, string $to): array
    {
        $ledger = self::totals($tid, $from, $to);
        $rows = self::byProduct($tid, $from, $to);
        $lines = ['revenue' => (int)array_sum(array_column($rows, 'revenue')), 'cogs' => (int)array_sum(array_column($rows, 'cogs'))];
        return ['ok' => $lines['revenue'] === $ledger['revenue'] && $lines['cogs'] === $ledger['cogs'], 'ledger' => $ledger, 'lines' => $lines];
    }
}
