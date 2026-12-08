<?php
declare(strict_types=1);

namespace Ims\Modules\Stock;

use Bizlq\Core\Database;
use RuntimeException;

// Serial numbers: one row per unit, every change logged.
final class Serials
{
    public const MAX = 80;
    public const EVENTS = ['received' => 'Received', 'sold' => 'Sold', 'returned' => 'Returned', 'voided' => 'Sale voided',
                           'removed' => 'Removed', 'found' => 'Found', 'written_off' => 'Written off'];

    public static function tracked(int $tid, int $pid): bool
    {
        return (int)Database::fetchValue('SELECT track_serials FROM products WHERE id = ? AND tenant_id = ?', [$pid, $tid]) === 1;
    }

    /** @return list<int> tracked ids among these products */
    public static function trackedOf(int $tid, array $pids): array
    {
        $pids = array_values(array_unique(array_filter(array_map('intval', $pids))));
        if (!$pids) return [];
        return array_map('intval', array_column(Database::fetchAll('SELECT id FROM products WHERE tenant_id = ? AND track_serials = 1 AND id IN ('
            . implode(',', array_fill(0, count($pids), '?')) . ')', array_merge([$tid], $pids)), 'id'));
    }

    /** @return list<string> one per line or comma, trimmed, no repeats */
    public static function parse(string|array|null $raw): array
    {
        $parts = is_array($raw) ? $raw : preg_split('/[\r\n,]+/', (string)$raw);
        $out = [];
        foreach ($parts as $s) {
            $s = trim(preg_replace('/\s+/', ' ', (string)$s));
            if ($s === '') continue;
            if (mb_strlen($s) > self::MAX || preg_match('/[\x00-\x1F\x7F]/', $s)) throw new RuntimeException('A serial number can be up to ' . self::MAX . ' characters.');
            if (in_array(mb_strtoupper($s), array_map('mb_strtoupper', $out), true)) throw new RuntimeException("Serial {$s} is listed twice.");
            $out[] = $s;
        }
        return $out;
    }

    /** Stock coming in: new serials, or removed ones found again. */
    public static function receive(int $tid, int $pid, array $serials, string $event, ?string $refType, ?int $refId, ?int $actor, ?string $note = null): void
    {
        foreach ($serials as $s) {
            $row = self::row($tid, $pid, $s);
            if ($row && $row['status'] === 'in_stock') throw new RuntimeException("Serial {$s} is already in stock.");
            if ($row && $row['status'] === 'sold') throw new RuntimeException("Serial {$s} was sold on Sale #{$row['sale_id']}. Record a return instead.");
            if ($row) {
                Database::query("UPDATE product_serials SET status = 'in_stock', sale_id = NULL, sale_item_id = NULL, received_at = COALESCE(received_at, NOW()) WHERE id = ?", [(int)$row['id']]);
                $id = (int)$row['id'];
            } else {
                Database::query("INSERT INTO product_serials (tenant_id, product_id, serial, status, received_at) VALUES (?,?,?,'in_stock',NOW())", [$tid, $pid, $s]);
                $id = (int)Database::lastInsertId();
            }
            self::log($tid, $id, $event, $refType, $refId, $actor, $note);
        }
    }

    /** A sale takes these serials; unknown ones are recorded as sold. */
    public static function sell(int $tid, int $pid, int $saleId, int $saleItemId, array $serials, ?int $actor): void
    {
        foreach ($serials as $s) {
            $row = self::row($tid, $pid, $s);
            if ($row && $row['status'] === 'sold') throw new RuntimeException("Serial {$s} was already sold on Sale #{$row['sale_id']}.");
            if ($row && $row['status'] === 'removed') throw new RuntimeException("Serial {$s} was written off. Adjust the stock first if it was found.");
            if ($row) {
                Database::query("UPDATE product_serials SET status = 'sold', sale_id = ?, sale_item_id = ? WHERE id = ?", [$saleId, $saleItemId, (int)$row['id']]);
                $id = (int)$row['id']; $note = null;
            } else {
                Database::query("INSERT INTO product_serials (tenant_id, product_id, serial, status, sale_id, sale_item_id) VALUES (?,?,?,'sold',?,?)", [$tid, $pid, $s, $saleId, $saleItemId]);
                $id = (int)Database::lastInsertId(); $note = 'Not received on record';
            }
            self::log($tid, $id, 'sold', 'sale_item', $saleItemId, $actor, $note);
        }
    }

    /** A voided sale puts every serial it still holds back. */
    public static function voidSale(int $tid, int $saleId, ?int $actor): void
    {
        foreach (Database::fetchAll("SELECT id FROM product_serials WHERE tenant_id = ? AND sale_id = ? AND status = 'sold' FOR UPDATE", [$tid, $saleId]) as $r) {
            Database::query("UPDATE product_serials SET status = 'in_stock', sale_id = NULL, sale_item_id = NULL WHERE id = ?", [(int)$r['id']]);
            self::log($tid, (int)$r['id'], 'voided', 'sale', $saleId, $actor, null);
        }
    }

    /** Returned serials come back to stock, or are written off. */
    public static function returnItems(int $tid, int $saleItemId, array $serials, bool $writeOff, int $returnId, ?int $actor): void
    {
        foreach ($serials as $s) {
            $row = Database::fetchOne("SELECT id FROM product_serials WHERE tenant_id = ? AND sale_item_id = ? AND serial = ? AND status = 'sold' FOR UPDATE", [$tid, $saleItemId, $s]);
            if (!$row) throw new RuntimeException("Serial {$s} is not on this sale line, or it was already returned.");
            Database::query('UPDATE product_serials SET status = ?, sale_id = NULL, sale_item_id = NULL WHERE id = ?', [$writeOff ? 'removed' : 'in_stock', (int)$row['id']]);
            self::log($tid, (int)$row['id'], $writeOff ? 'written_off' : 'returned', 'return', $returnId, $actor, null);
        }
    }

    /** An adjustment removes these in-stock serials. */
    public static function remove(int $tid, int $pid, array $serials, ?int $actor, ?string $note): void
    {
        foreach ($serials as $s) {
            $row = self::row($tid, $pid, $s);
            if (!$row || $row['status'] !== 'in_stock') throw new RuntimeException("Serial {$s} is not in stock.");
            Database::query("UPDATE product_serials SET status = 'removed' WHERE id = ?", [(int)$row['id']]);
            self::log($tid, (int)$row['id'], 'removed', null, null, $actor, $note);
        }
    }

    /** @return list<string> */
    public static function inStock(int $tid, int $pid, int $limit = 500): array
    {
        return array_column(Database::fetchAll("SELECT serial FROM product_serials WHERE tenant_id = ? AND product_id = ? AND status = 'in_stock' ORDER BY serial LIMIT " . max(1, $limit), [$tid, $pid]), 'serial');
    }

    public static function inUse(int $tid): bool
    {
        return (bool)Database::fetchValue('SELECT 1 FROM products WHERE tenant_id = ? AND track_serials = 1 AND is_deleted = 0 LIMIT 1', [$tid]);
    }

    public static function inStockCount(int $tid, int $pid): int
    {
        return (int)Database::fetchValue("SELECT COUNT(*) FROM product_serials WHERE tenant_id = ? AND product_id = ? AND status = 'in_stock'", [$tid, $pid]);
    }

    /** @return array<int, list<string>> sale item id => serials sold on it */
    public static function forSaleItems(int $tid, array $itemIds): array
    {
        $itemIds = array_values(array_filter(array_map('intval', $itemIds)));
        if (!$itemIds) return [];
        $out = [];
        foreach (Database::fetchAll("SELECT e.ref_id, s.serial FROM serial_events e JOIN product_serials s ON s.id = e.serial_id
                                      WHERE e.tenant_id = ? AND e.event = 'sold' AND e.ref_type = 'sale_item' AND e.ref_id IN (" . implode(',', $itemIds) . ') ORDER BY e.id', [$tid]) as $r) {
            $out[(int)$r['ref_id']][] = $r['serial'];
        }
        return $out;
    }

    /** @return array<int, list<string>> sale item id => serials still returnable */
    public static function returnable(int $tid, array $itemIds): array
    {
        $itemIds = array_values(array_filter(array_map('intval', $itemIds)));
        if (!$itemIds) return [];
        $out = [];
        foreach (Database::fetchAll("SELECT sale_item_id, serial FROM product_serials WHERE tenant_id = ? AND status = 'sold' AND sale_item_id IN (" . implode(',', $itemIds) . ') ORDER BY serial', [$tid]) as $r) {
            $out[(int)$r['sale_item_id']][] = $r['serial'];
        }
        return $out;
    }

    /** @return list<array> every unit with this serial, with its history */
    public static function find(int $tid, string $serial): array
    {
        $rows = Database::fetchAll('SELECT s.*, p.name AS product_name FROM product_serials s JOIN products p ON p.id = s.product_id AND p.tenant_id = s.tenant_id
                                     WHERE s.tenant_id = ? AND s.serial = ? ORDER BY s.id', [$tid, trim($serial)]);
        foreach ($rows as &$r) {
            $r['events'] = Database::fetchAll("SELECT e.event, e.ref_type, e.ref_id, e.note, e.created_at,
                                                      COALESCE(si.sale_id, rt.sale_id) AS sale_id, COALESCE(sa.customer_name, c.name) AS customer
                                                 FROM serial_events e
                                                 LEFT JOIN sale_items si ON e.ref_type = 'sale_item' AND si.id = e.ref_id AND si.tenant_id = e.tenant_id
                                                 LEFT JOIN `returns` rt ON e.ref_type = 'return' AND rt.id = e.ref_id AND rt.tenant_id = e.tenant_id
                                                 LEFT JOIN sales sa ON sa.id = si.sale_id AND sa.tenant_id = e.tenant_id
                                                 LEFT JOIN customers c ON c.id = sa.customer_id AND c.tenant_id = e.tenant_id
                                                WHERE e.tenant_id = ? AND e.serial_id = ? ORDER BY e.id DESC", [$tid, (int)$r['id']]);
        }
        return $rows;
    }

    /** @return ?array{product_id:int, serial:string} an in-stock unit, for the till's scan */
    public static function lookupInStock(int $tid, string $serial): ?array
    {
        $r = Database::fetchAll("SELECT s.product_id, s.serial FROM product_serials s JOIN products p ON p.id = s.product_id AND p.tenant_id = s.tenant_id AND p.is_deleted = 0
                                  WHERE s.tenant_id = ? AND s.serial = ? AND s.status = 'in_stock' LIMIT 2", [$tid, trim($serial)]);
        return count($r) === 1 ? ['product_id' => (int)$r[0]['product_id'], 'serial' => $r[0]['serial']] : null;
    }

    private static function row(int $tid, int $pid, string $s): ?array
    {
        return Database::fetchOne('SELECT id, status, sale_id FROM product_serials WHERE tenant_id = ? AND product_id = ? AND serial = ? FOR UPDATE', [$tid, $pid, $s]);
    }

    private static function log(int $tid, int $serialId, string $event, ?string $refType, ?int $refId, ?int $actor, ?string $note): void
    {
        Database::query('INSERT INTO serial_events (tenant_id, serial_id, event, ref_type, ref_id, note, created_by, created_at) VALUES (?,?,?,?,?,?,?,NOW())',
            [$tid, $serialId, $event, $refType, $refId, $note !== null ? mb_substr($note, 0, 160) : null, $actor]);
    }
}
