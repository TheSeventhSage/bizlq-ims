<?php
declare(strict_types=1);

namespace Ims\Modules\Stock;

use Bizlq\Core\Database;
use Bizlq\Core\Money;
use RuntimeException;

// Cost of stock: simple product cost, FIFO lots, or weighted average.
final class Costing
{
    public const METHODS = ['simple', 'fifo', 'average'];
    private const STOCK_IN = ['adjustment', 'intake', 'purchase', 'return', 'reversal', 'cycle_count', 'opening_count', 'closing_adjustment', 'opening', 'closing'];

    public static function method(int $tid): string
    {
        $v = Database::fetchValue("SELECT `value` FROM tenant_settings WHERE tenant_id = ? AND `key` = 'stock.costing'", [$tid]);
        // Unset: Enterprise keeps FIFO as today, others simple.
        $m = $v === false || $v === null
            ? (Database::fetchValue('SELECT tier FROM tenants WHERE id = ?', [$tid]) === 'enterprise' ? 'fifo' : 'simple')
            : (string)json_decode((string)$v, true);
        return in_array($m, self::METHODS, true) ? $m : 'simple';
    }

    /** Called by Stock for every movement, after it is written. */
    public static function onMove(int $tid, int $pid, string $type, int $delta, int $before, ?int $unitCost, ?int $grnLineId): void
    {
        $method = self::method($tid);
        if ($method === 'simple' || $delta === 0) return;
        if ($delta > 0 && in_array($type, self::STOCK_IN, true)) self::stockIn($tid, $pid, $method, $delta, $before, $unitCost, $grnLineId);
        elseif ($delta < 0 && in_array($type, self::STOCK_IN, true)) self::loss($tid, $pid, $method, -$delta);
    }

    /** Signed cost of a stock change, in kobo; call before onMove. */
    public static function value(int $tid, int $pid, int $delta, ?int $unitCost = null): int
    {
        if ($delta === 0) return 0;
        $method = self::method($tid);
        $productCost = (int)Database::fetchValue('SELECT cost_price FROM products WHERE id = ? AND tenant_id = ?', [$pid, $tid]);
        if ($delta > 0) {
            if ($unitCost !== null || $method !== 'average') return Money::mulQty($unitCost ?? $productCost, Qty::str($delta));
            return self::avgValue(self::average($tid, $pid) ?? (string)$productCost, $delta);
        }
        $q = -$delta;
        if ($method === 'average') return -self::avgValue(self::average($tid, $pid) ?? (string)$productCost, $q);
        if ($method === 'simple') return -Money::mulQty($productCost, Qty::str($q));
        $total = 0;
        foreach (Database::fetchAll('SELECT quantity_remaining, unit_cost FROM cost_lots WHERE tenant_id = ? AND product_id = ? AND quantity_remaining > 0 ORDER BY id', [$tid, $pid]) as $lot) {
            if ($q <= 0) break;
            $take = min($q, Qty::of($lot['quantity_remaining']));
            $total += Money::mulQty((int)$lot['unit_cost'], Qty::str($take));
            $q -= $take;
        }
        return -($total + ($q > 0 ? Money::mulQty($productCost, Qty::str($q)) : 0));
    }

    /** Cost of goods for one sale line, in kobo. */
    public static function saleCost(int $tid, int $saleId, int $itemId, int $pid, float|string $qty, int $productCost): int
    {
        return match (self::method($tid)) {
            'fifo' => \CostLotModel::consumeFifo($saleId, $itemId, $pid, (float)$qty, $productCost, $tid),
            'average' => self::avgValue(self::average($tid, $pid) ?? (string)$productCost, Qty::of($qty)),
            default => Money::mulQty($productCost, $qty),
        };
    }

    /** A voided sale's stock comes back at the cost it left at. */
    public static function restoreSale(int $tid, int $saleId, array $items): void
    {
        $method = self::method($tid);
        \CostLotModel::restoreForSale($saleId, $tid);
        if ($method !== 'average') return;
        foreach ($items as $it) {
            $q = Qty::of($it['quantity']);
            $now = Qty::of(Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ? AND tenant_id = ?', [(int)$it['product_id'], $tid]));
            self::stockIn($tid, (int)$it['product_id'], 'average', $q, $now - $q, (int)$it['unit_cost'], null);
        }
    }

    /** Switch method: close every lot, then open one per product at the old cost. */
    public static function switchTo(int $tid, string $from, string $to): array
    {
        if (!in_array($to, self::METHODS, true) || $from === $to) return ['closed' => 0, 'opened' => 0];
        if ((int)Database::fetchValue("SELECT COUNT(*) FROM business_days WHERE tenant_id = ? AND status = 'open'", [$tid]) > 0) {
            throw new RuntimeException('Close the business day before changing the costing method.');
        }
        $rows = Database::fetchAll(
            'SELECT i.product_id, i.quantity, i.avg_cost, p.cost_price,
                    (SELECT SUM(l.quantity_remaining * l.unit_cost) / NULLIF(SUM(l.quantity_remaining), 0) FROM cost_lots l WHERE l.tenant_id = i.tenant_id AND l.product_id = i.product_id AND l.quantity_remaining > 0) AS lot_cost
             FROM inventory i JOIN products p ON p.id = i.product_id WHERE i.tenant_id = ? ORDER BY i.product_id FOR UPDATE', [$tid]);
        $closed = (int)Database::query('UPDATE cost_lots SET quantity_remaining = 0 WHERE tenant_id = ? AND quantity_remaining > 0', [$tid])->rowCount();
        Database::query('UPDATE inventory SET avg_cost = NULL WHERE tenant_id = ?', [$tid]);
        $opened = 0;
        foreach ($rows as $r) {
            if (Qty::of($r['quantity']) <= 0) continue;
            $cost = match ($from) { 'average' => (string)($r['avg_cost'] ?? $r['cost_price']), 'fifo' => (string)($r['lot_cost'] ?? $r['cost_price']), default => (string)$r['cost_price'] };
            if ($to === 'fifo') { \CostLotModel::addLot((int)$r['product_id'], (int)round((float)$cost), (float)$r['quantity'], null, $tid); $opened++; }
            if ($to === 'average') { self::setAverage($tid, (int)$r['product_id'], bcadd($cost, '0', 4)); $opened++; }
        }
        return ['closed' => $closed, 'opened' => $opened];
    }

    public static function average(int $tid, int $pid): ?string
    {
        $v = Database::fetchValue('SELECT avg_cost FROM inventory WHERE product_id = ? AND tenant_id = ?', [$pid, $tid]);
        return $v === false || $v === null ? null : (string)$v;
    }

    private static function stockIn(int $tid, int $pid, string $method, int $q, int $before, ?int $unitCost, ?int $grnLineId): void
    {
        $productCost = (int)Database::fetchValue('SELECT cost_price FROM products WHERE id = ? AND tenant_id = ?', [$pid, $tid]);
        if ($method === 'fifo') {
            \CostLotModel::addLot($pid, $unitCost ?? $productCost, Qty::float($q), $grnLineId, $tid);
            return;
        }
        $avg = self::average($tid, $pid) ?? (string)$productCost;
        $in = $unitCost !== null ? (string)$unitCost : $avg;
        // Zero or negative stock takes the incoming cost outright.
        $new = $before <= 0 ? $in : bcdiv(bcadd(bcmul((string)$before, $avg, 8), bcmul((string)$q, $in, 8), 8), (string)($before + $q), 4);
        self::setAverage($tid, $pid, bcadd($new, '0', 4));
    }

    private static function loss(int $tid, int $pid, string $method, int $q): void
    {
        if ($method !== 'fifo') return;
        $left = $q;
        foreach (Database::fetchAll('SELECT id, quantity_remaining FROM cost_lots WHERE tenant_id = ? AND product_id = ? AND quantity_remaining > 0 ORDER BY id FOR UPDATE', [$tid, $pid]) as $lot) {
            if ($left <= 0) break;
            $take = min($left, Qty::of($lot['quantity_remaining']));
            Database::query('UPDATE cost_lots SET quantity_remaining = quantity_remaining - ? WHERE id = ?', [Qty::str($take), (int)$lot['id']]);
            $left -= $take;
        }
    }

    private static function setAverage(int $tid, int $pid, string $avg): void
    {
        Database::query('UPDATE inventory SET avg_cost = ? WHERE product_id = ? AND tenant_id = ?', [$avg, $pid, $tid]);
    }

    private static function avgValue(string $avg, int $q): int
    {
        return (int)bcdiv(bcadd(bcmul($avg, (string)$q, 8), bcdiv((string)Qty::SCALE, '2', 8), 8), (string)Qty::SCALE, 0);
    }
}
