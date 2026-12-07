<?php
declare(strict_types=1);

namespace Ims\Modules\Stock;

use Bizlq\Core\Database;
use RuntimeException;

// The only writer of inventory, stock_by_location and stock_movements.
final class Stock
{
    public const TRANSIT = 0;
    private const REFERENCE_TYPES = ['sale' => 'sale', 'void' => 'sale', 'purchase' => 'grn', 'return' => 'return', 'transfer' => 'transfer', 'intake' => 'batch'];
    // Changes with no sale or purchase behind them; their cost is kept.
    public const VALUED = ['adjustment', 'cycle_count', 'opening_count', 'closing_adjustment'];
    public const REASONS = ['damaged' => 'Damaged', 'expired' => 'Expired', 'missing' => 'Missing or theft', 'found' => 'Found', 'correction' => 'Correction', 'count' => 'Count difference'];
    public const LOSS_REASONS = ['damaged', 'expired', 'missing', 'correction'];
    public const GAIN_REASONS = ['found', 'correction'];

    /** Apply a signed change; returns the new product total. Call inside a transaction. */
    public static function post(int $tid, int $pid, float|int|string $delta, string $type, ?int $ref, string $notes, ?int $locationId = null, ?int $unitCost = null, ?int $grnLineId = null, ?string $reason = null): float
    {
        $d = Qty::of($delta);
        $loc = self::location($locationId, $tid);
        $current = self::lockRow($pid, $tid);
        $new = $current + $d;
        if ($new < 0) throw new RuntimeException('Insufficient stock: movement would drive quantity below zero.');
        if ($loc['non_main'] !== null) {
            $at = self::lockLocationRow($pid, $loc['non_main'], $tid);
            if ($at + $d < 0) throw new RuntimeException('Insufficient stock at this location.');
            self::setLocationRow($pid, $loc['non_main'], $tid, $at + $d);
        } elseif ($d < 0 && class_exists('Tier') && \Tier::feature('locations')) {
            if ($new - self::heldElsewhere($pid, $tid) < 0) throw new RuntimeException('Insufficient stock at the Main Location.');
        }
        self::setTotal($pid, $tid, $new);
        $value = in_array($type, self::VALUED, true) ? Costing::value($tid, $pid, $d, $unitCost) : null;
        self::record($tid, $pid, $loc['ledger'], $type, $d, $ref, $notes, $reason, $value);
        Costing::onMove($tid, $pid, $type, $d, $current, $unitCost, $grnLineId);
        return Qty::float($new);
    }

    /** Set a counted quantity; returns the change applied. Call inside a transaction. */
    public static function count(int $tid, int $pid, float|int|string $target, string $type, ?int $ref, string $notes, ?int $locationId = null, ?int $unitCost = null, ?string $reason = null): float
    {
        $t = Qty::of($target);
        if ($t < 0) throw new RuntimeException('A count cannot be negative.');
        $loc = self::location($locationId, $tid);
        $current = self::lockRow($pid, $tid);
        if ($locationId === null) {
            // A whole-product count cannot go below stock held elsewhere.
            if ($t < self::heldElsewhere($pid, $tid)) throw new RuntimeException('The count is below the stock held at other locations. Count each location instead.');
            $d = $t - $current;
        } elseif ($loc['non_main'] !== null) {
            $d = $t - self::lockLocationRow($pid, $loc['non_main'], $tid);
            self::setLocationRow($pid, $loc['non_main'], $tid, $t);
        } else {
            $d = $t - ($current - self::heldElsewhere($pid, $tid));
        }
        self::setTotal($pid, $tid, $current + $d);
        if ($d !== 0) self::record($tid, $pid, $loc['ledger'], $type, $d, $ref, $notes, $reason ?? ($type === 'adjustment' ? null : 'count'), Costing::value($tid, $pid, $d, $unitCost));
        Costing::onMove($tid, $pid, $type, $d, $current, $unitCost, null);
        return Qty::float($d);
    }

    /** Lock products in ascending id order; returns pid => quantity. */
    // Stock at one place: whole product, Main, or a branch.
    public static function onHandAt(int $tid, int $pid, ?int $locationId, bool $lock = false): int
    {
        $loc = self::location($locationId, $tid);
        if ($loc['non_main'] !== null) {
            if ($lock) return self::lockLocationRow($pid, $loc['non_main'], $tid);
            return Qty::of(Database::fetchValue('SELECT quantity FROM stock_by_location WHERE tenant_id = ? AND location_id = ? AND product_id = ?', [$tid, $loc['non_main'], $pid]) ?: 0);
        }
        $total = $lock ? self::lockRow($pid, $tid) : Qty::of(Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ? AND tenant_id = ?', [$pid, $tid]) ?: 0);
        return $locationId ? $total - self::heldElsewhere($pid, $tid) : $total;
    }

    // Set a counted figure, refusing if stock moved meanwhile.
    public static function countIfUnchanged(int $tid, int $pid, float|int|string $target, float|int|string $seen, string $notes, ?int $locationId = null, ?string $reason = null): float
    {
        if (!Database::inTransaction()) throw new \LogicException('Count inside a transaction.');
        self::lockRow($pid, $tid);
        if (self::onHandAt($tid, $pid, $locationId, true) !== Qty::of($seen)) {
            throw new RuntimeException('Stock changed while you were counting. Check the new figure and try again.');
        }
        return self::count($tid, $pid, $target, 'adjustment', null, $notes, $locationId, null, $reason);
    }

    public static function lock(int $tid, array $pids): array
    {
        $pids = array_values(array_unique(array_map('intval', $pids)));
        sort($pids);
        $out = [];
        foreach ($pids as $pid) $out[$pid] = Qty::float(self::lockRow($pid, $tid));
        return $out;
    }

    /** Change one non-Main location row by a signed delta, refusing negatives. */
    public static function shiftAt(int $tid, int $pid, int $locationId, float|int|string $delta): void
    {
        $new = self::lockLocationRow($pid, $locationId, $tid) + Qty::of($delta);
        if ($new < 0) throw new RuntimeException('Insufficient stock at source location.');
        self::setLocationRow($pid, $locationId, $tid, $new);
    }

    /** A ledger row for a transfer leg; Main is its own id, transit is 0. */
    public static function transferLeg(int $tid, int $pid, int $locationId, float|int|string $qty, int $transferId, string $notes): void
    {
        self::record($tid, $pid, $locationId, 'transfer', Qty::of($qty), $transferId, $notes);
    }

    /** Drop a location's stock rows; refuses if a non-Main row holds stock. */
    public static function clearLocation(int $tid, int $locationId): void
    {
        $held = Database::fetchValue('SELECT COUNT(*) FROM stock_by_location s JOIN locations l ON l.id = s.location_id
                                      WHERE s.tenant_id = ? AND s.location_id = ? AND l.is_main = 0 AND s.quantity <> 0', [$tid, $locationId]);
        if ((int)$held > 0) throw new RuntimeException('This location still holds stock.');
        Database::query('DELETE FROM stock_by_location WHERE tenant_id = ? AND location_id = ?', [$tid, $locationId]);
    }

    public static function mainId(int $tid): ?int
    {
        $id = Database::fetchValue('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1 ORDER BY id LIMIT 1', [$tid]);
        return $id ? (int)$id : null;
    }

    /** @return array{ledger:?int, non_main:?int} */
    private static function location(?int $locationId, int $tid): array
    {
        if (!$locationId) return ['ledger' => self::mainId($tid), 'non_main' => null];
        $loc = Database::fetchOne('SELECT id, is_main FROM locations WHERE id = ? AND tenant_id = ?', [$locationId, $tid]);
        if (!$loc) throw new RuntimeException('Unknown stock location.');
        return ['ledger' => (int)$loc['id'], 'non_main' => (int)$loc['is_main'] === 1 ? null : (int)$loc['id']];
    }

    private static function record(int $tid, int $pid, ?int $locationId, string $type, int $qty, ?int $ref, string $notes, ?string $reason = null, ?int $value = null): void
    {
        if ($reason !== null && !isset(self::REASONS[$reason])) throw new RuntimeException('Unknown reason for a stock change.');
        $after = Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ? AND tenant_id = ?', [$pid, $tid]);
        Database::query(
            'INSERT INTO stock_movements (tenant_id, product_id, location_id, movement_type, quantity, reference_id, notes, reason, value, created_by, balance_after, reference_type)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
            [$tid, $pid, $locationId, $type, Qty::str($qty), $ref, $notes, $reason, $value, \CurrentContext::actorId(),
             $after !== false && $after !== null ? $after : null, $ref ? (self::REFERENCE_TYPES[$type] ?? null) : null]);
    }

    private static function lockRow(int $pid, int $tid): int
    {
        $q = Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ? AND tenant_id = ? FOR UPDATE', [$pid, $tid]);
        if ($q === false || $q === null) {
            if (!Database::fetchValue('SELECT 1 FROM products WHERE id = ? AND tenant_id = ?', [$pid, $tid])) throw new RuntimeException('Unknown product.');
            Database::query('INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?, ?, 0)', [$tid, $pid]);
            return 0;
        }
        return Qty::of($q);
    }

    private static function lockLocationRow(int $pid, int $locationId, int $tid): int
    {
        $q = Database::fetchValue('SELECT quantity FROM stock_by_location WHERE tenant_id = ? AND location_id = ? AND product_id = ? FOR UPDATE', [$tid, $locationId, $pid]);
        if ($q === false || $q === null) {
            Database::query('INSERT INTO stock_by_location (tenant_id, location_id, product_id, quantity) VALUES (?, ?, ?, 0)', [$tid, $locationId, $pid]);
            return 0;
        }
        return Qty::of($q);
    }

    private static function setTotal(int $pid, int $tid, int $q): void
    {
        Database::query('UPDATE inventory SET quantity = ? WHERE product_id = ? AND tenant_id = ?', [Qty::str($q), $pid, $tid]);
    }

    private static function setLocationRow(int $pid, int $locationId, int $tid, int $q): void
    {
        Database::query('UPDATE stock_by_location SET quantity = ? WHERE tenant_id = ? AND location_id = ? AND product_id = ?', [Qty::str($q), $tid, $locationId, $pid]);
    }

    private static function heldElsewhere(int $pid, int $tid): int
    {
        return Qty::of(Database::fetchValue(
            "SELECT COALESCE((SELECT SUM(s.quantity) FROM stock_by_location s JOIN locations l ON l.id = s.location_id WHERE s.tenant_id = ? AND s.product_id = ? AND l.is_main = 0), 0)
                  + COALESCE((SELECT SUM(quantity) FROM stock_transfers WHERE tenant_id = ? AND product_id = ? AND status = 'in_transit'), 0)", [$tid, $pid, $tid, $pid]));
    }
}
