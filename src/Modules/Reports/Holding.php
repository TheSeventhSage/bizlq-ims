<?php
declare(strict_types=1);

namespace Ims\Modules\Reports;

use Bizlq\Core\Database;
use Bizlq\Core\Money;
use Ims\Modules\Stock\{Qty, Stock};

// What holding stock costs: value, days of stock, losses.
final class Holding
{
    /** @return array{stock_value:int, avg_value:int, cogs:int, days:int, days_of_stock:?float, turns:?float, monthly:int, dead_value:int, dead_monthly:int, losses:int, found:int, by_reason:list<array>, slowest:list<array>} */
    public static function report(int $tid, string $from, string $to, int $ratePct): array
    {
        $start = $from . ' 00:00:00';
        $after = (new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $days = (int)(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days + 1;

        $moved = [];
        foreach (Database::fetchAll('SELECT product_id, SUM(quantity) AS since_start, SUM(CASE WHEN created_at >= ? THEN quantity ELSE 0 END) AS since_end
                                     FROM stock_movements WHERE tenant_id = ? AND created_at >= ? GROUP BY product_id', [$after, $tid, $start]) as $m) {
            $moved[(int)$m['product_id']] = [Qty::of($m['since_start']), Qty::of($m['since_end'])];
        }
        $cogs = [];
        foreach (Database::fetchAll("SELECT si.product_id, SUM(si.line_cogs) AS c FROM sale_items si JOIN sales s ON s.id = si.sale_id
                                     WHERE s.tenant_id = ? AND s.status = 'completed' AND s.sale_date BETWEEN ? AND ? GROUP BY si.product_id", [$tid, $from, $to]) as $c) {
            $cogs[(int)$c['product_id']] = (int)$c['c'];
        }
        foreach (Database::fetchAll('SELECT rl.product_id, SUM(rl.line_cogs) AS c FROM return_lines rl JOIN returns r ON r.id = rl.return_id
                                     WHERE r.tenant_id = ? AND r.return_date BETWEEN ? AND ? GROUP BY rl.product_id', [$tid, $from, $to]) as $c) {
            $cogs[(int)$c['product_id']] = ($cogs[(int)$c['product_id']] ?? 0) - (int)$c['c'];
        }

        $stockValue = $avgTotal = $cogsTotal = $deadValue = 0;
        $rows = [];
        foreach (Database::fetchAll('SELECT p.id, p.name, p.unit, p.cost_price, COALESCE(i.quantity, 0) AS qty FROM products p
                                     LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
                                     WHERE p.tenant_id = ? AND p.is_deleted = 0', [$tid]) as $p) {
            $pid = (int)$p['id']; $cost = (int)$p['cost_price']; $now = Qty::of($p['qty']);
            [$sinceStart, $sinceEnd] = $moved[$pid] ?? [0, 0];
            $atEnd = $now - $sinceEnd;
            $avg = intdiv(Money::mulQty($cost, Qty::str(max(0, $now - $sinceStart))) + Money::mulQty($cost, Qty::str(max(0, $atEnd))), 2);
            $value = Money::mulQty($cost, Qty::str(max(0, $now)));
            $sold = max(0, $cogs[$pid] ?? 0);
            $stockValue += $value; $avgTotal += $avg; $cogsTotal += $sold;
            if ($now > 0 && $sold === 0) $deadValue += $value;
            if ($now > 0) $rows[] = ['name' => $p['name'], 'unit' => $p['unit'], 'quantity' => Qty::float($now), 'value' => $value,
                                     'days' => $sold > 0 ? round($avg * $days / $sold, 1) : null];
        }
        usort($rows, fn($a, $b) => [$a['days'] === null ? 0 : 1, -($a['days'] ?? 0), -$a['value']] <=> [$b['days'] === null ? 0 : 1, -($b['days'] ?? 0), -$b['value']]);

        $byReason = [];
        $losses = $found = 0;
        foreach (Database::fetchAll('SELECT reason, COUNT(*) AS n, SUM(value) AS v FROM stock_movements
                                     WHERE tenant_id = ? AND value IS NOT NULL AND value <> 0 AND created_at >= ? AND created_at < ? GROUP BY reason, value < 0', [$tid, $start, $after]) as $r) {
            $v = (int)$r['v'];
            if ($v < 0) { $losses += -$v; $byReason[] = ['reason' => $r['reason'], 'label' => Stock::REASONS[$r['reason']] ?? 'No reason given', 'count' => (int)$r['n'], 'value' => -$v]; }
            elseif ($r['reason'] === 'found') $found += $v;
        }
        usort($byReason, fn($a, $b) => $b['value'] <=> $a['value']);

        return [
            'stock_value' => $stockValue, 'avg_value' => $avgTotal, 'cogs' => $cogsTotal, 'days' => $days,
            'days_of_stock' => $cogsTotal > 0 ? round($avgTotal * $days / $cogsTotal, 1) : null,
            'turns' => $avgTotal > 0 && $cogsTotal > 0 ? round($cogsTotal / $avgTotal * 365 / $days, 1) : null,
            'monthly' => Money::ratio($stockValue, $ratePct, 1200), 'dead_value' => $deadValue, 'dead_monthly' => Money::ratio($deadValue, $ratePct, 1200),
            'losses' => $losses, 'found' => $found, 'by_reason' => $byReason, 'slowest' => array_slice($rows, 0, 10),
        ];
    }
}
