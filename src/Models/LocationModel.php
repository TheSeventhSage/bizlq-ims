<?php
/**
 * LocationModel - warehouses/stores and per-location stock (FR-LOC-01/02). Enterprise-tier.
 *
 * Stock model: the **Main Location holds the balancing remainder**. Explicit per-location rows
 * in `stock_by_location` are kept only for NON-main locations; the Main Location's on-hand is
 * derived as (product total on-hand − Σ other locations). This means ordinary sales/receipts -
 * which change only the product total via the perpetual ledger - never need per-location writes,
 * and the invariant "Σ locations == product total" holds by construction. SMB is unaffected.
 */
class LocationModel
{
    public static function all(?int $tenantId = null, bool $activeOnly = false): array
    {
        $tenantId ??= Tenant::id();
        $sql = 'SELECT * FROM locations WHERE tenant_id = ?';
        if ($activeOnly) $sql .= ' AND is_active = 1';
        $sql .= ' ORDER BY is_main DESC, name';
        return Database::fetchAll($sql, [$tenantId]);
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM locations WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    public static function mainId(?int $tenantId = null): ?int
    {
        $tenantId ??= Tenant::id();
        $r = Database::fetchOne('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1 LIMIT 1', [$tenantId]);
        return $r ? (int)$r['id'] : null;
    }

    public static function create(string $name, ?string $address, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $name = trim($name);
        if ($name === '') return [false, 'Location name is required.'];
        if (Database::fetchOne('SELECT id FROM locations WHERE tenant_id = ? AND name = ?', [$tenantId, $name])) {
            return [false, 'A location with that name already exists.'];
        }
        Database::query('INSERT INTO locations (tenant_id, name, is_main, address, is_active) VALUES (?,?,0,?,1)',
            [$tenantId, $name, $address ?: null]);
        $newId = (int)Database::lastInsertId();
        AuditModel::log('location.create', 'location', $newId, null, ['name' => $name, 'address' => $address], $tenantId);
        return [true, $newId];
    }

    public static function update(int $id, string $name, ?string $address, bool $active, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $loc = self::find($id, $tenantId);
        if (!$loc) return [false, 'Location not found.'];
        $name = trim($name);
        if ($name === '') return [false, 'Location name is required.'];
        $clash = Database::fetchOne('SELECT id FROM locations WHERE tenant_id = ? AND name = ? AND id <> ?', [$tenantId, $name, $id]);
        if ($clash) return [false, 'Another location already uses that name.'];
        // The Main Location cannot be deactivated (every Enterprise tenant needs it - FR-LOC-01).
        $isActive = (int)$loc['is_main'] === 1 ? 1 : ($active ? 1 : 0);
        Database::query('UPDATE locations SET name=?, address=?, is_active=? WHERE id=? AND tenant_id=?',
            [$name, $address ?: null, $isActive, $id, $tenantId]);
        AuditModel::log('location.update', 'location', $id, AuditModel::snap($loc, ['name', 'address', 'is_active']), ['name' => $name, 'address' => $address, 'is_active' => $isActive], $tenantId);
        return [true, ''];
    }

    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $loc = self::find($id, $tenantId);
        if (!$loc) return [false, 'Location not found.'];
        if ((int)$loc['is_main'] === 1) return [false, 'The Main Location cannot be deleted.'];
        $stock = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM stock_by_location WHERE location_id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($stock > 0.0001) return [false, 'This location still holds stock. Transfer it out first.'];
        $used = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_transfers WHERE (from_location_id = ? OR to_location_id = ?) AND tenant_id = ?', [$id, $id, $tenantId]);
        if ($used > 0) return [false, 'This location has transfer history; deactivate it instead.'];
        Database::query('DELETE FROM stock_by_location WHERE location_id = ? AND tenant_id = ?', [$id, $tenantId]);
        AuditModel::log('location.delete', 'location', $id, AuditModel::snap($loc, ['name', 'address']), null, $tenantId);
        Database::query('DELETE FROM user_locations WHERE location_id = ? AND tenant_id = ?', [$id, $tenantId]);
        Database::query('DELETE FROM locations WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }

    /** Σ of a product's quantity across NON-main locations. */
    public static function nonMainQty(int $productId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            "SELECT COALESCE(SUM(sbl.quantity),0)
             FROM stock_by_location sbl JOIN locations l ON l.id = sbl.location_id
             WHERE sbl.tenant_id = ? AND sbl.product_id = ? AND l.is_main = 0",
            [$tenantId, $productId]
        );
    }

    /** Quantity of a product dispatched between locations and not yet received (FR-LOC-03). */
    public static function inTransitQty(int $productId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            "SELECT COALESCE(SUM(quantity),0) FROM stock_transfers WHERE tenant_id = ? AND product_id = ? AND status = 'in_transit'",
            [$tenantId, $productId]
        );
    }

    /** Everything the Main Location does NOT hold: stock at other locations plus stock in transit. */
    public static function heldElsewhere(int $productId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return self::nonMainQty($productId, $tenantId) + self::inTransitQty($productId, $tenantId);
    }

    /** A product's on-hand at one location (Main is derived from the product total). */
    public static function productQtyAt(int $productId, int $locationId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        $loc = self::find($locationId, $tenantId);
        if (!$loc) return 0.0;
        if ((int)$loc['is_main'] === 1) {
            $total = (float)Database::fetchValue('SELECT COALESCE(quantity,0) FROM inventory WHERE product_id = ? AND tenant_id = ?', [$productId, $tenantId]);
            return round($total - self::heldElsewhere($productId, $tenantId), 2);
        }
        return (float)Database::fetchValue('SELECT COALESCE(quantity,0) FROM stock_by_location WHERE product_id = ? AND location_id = ? AND tenant_id = ?', [$productId, $locationId, $tenantId]);
    }

    /**
     * On-hand of every product at every active location in two queries, for screens that need the
     * whole grid (the sale builder). Returns [productId => [locationId => qty]]. Main is derived.
     */
    public static function stockMatrix(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $main = self::mainId($tenantId);
        $nonMain = []; $elsewhere = [];
        foreach (Database::fetchAll(
            'SELECT sbl.product_id, sbl.location_id, sbl.quantity
               FROM stock_by_location sbl JOIN locations l ON l.id = sbl.location_id
              WHERE sbl.tenant_id = ? AND l.is_main = 0 AND l.is_active = 1',
            [$tenantId]
        ) as $r) {
            $nonMain[(int)$r['product_id']][(int)$r['location_id']] = (float)$r['quantity'];
        }
        // Main = total less EVERYTHING held at non-main locations (active or not).
        foreach (Database::fetchAll(
            'SELECT sbl.product_id, SUM(sbl.quantity) AS q FROM stock_by_location sbl
               JOIN locations l ON l.id = sbl.location_id
              WHERE sbl.tenant_id = ? AND l.is_main = 0 GROUP BY sbl.product_id',
            [$tenantId]
        ) as $r) {
            $elsewhere[(int)$r['product_id']] = (float)$r['q'];
        }
        foreach (Database::fetchAll(
            "SELECT product_id, SUM(quantity) AS q FROM stock_transfers WHERE tenant_id = ? AND status = 'in_transit' GROUP BY product_id",
            [$tenantId]
        ) as $r) {
            $elsewhere[(int)$r['product_id']] = ($elsewhere[(int)$r['product_id']] ?? 0.0) + (float)$r['q'];
        }
        $matrix = [];
        foreach (Database::fetchAll('SELECT product_id, quantity FROM inventory WHERE tenant_id = ?', [$tenantId]) as $r) {
            $pid = (int)$r['product_id'];
            $matrix[$pid] = ($nonMain[$pid] ?? []) + ($main ? [$main => round((float)$r['quantity'] - ($elsewhere[$pid] ?? 0.0), 2)] : []);
        }
        return $matrix;
    }

    /** Per-location on-hand for a product across all active locations. */
    public static function breakdown(int $productId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $out = [];
        foreach (self::all($tenantId, true) as $loc) {
            $out[] = ['location' => $loc['name'], 'is_main' => (int)$loc['is_main'],
                      'quantity' => self::productQtyAt($productId, (int)$loc['id'], $tenantId)];
        }
        return $out;
    }

    /** Locations with total item count + stock value (Main derived from the remainder). */
    public static function overview(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $totalQty = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM inventory WHERE tenant_id = ?', [$tenantId]);
        $totalVal = (int)Database::fetchValue(
            'SELECT COALESCE(SUM(ROUND(i.quantity * p.cost_price)),0) FROM inventory i JOIN products p ON p.id = i.product_id WHERE i.tenant_id = ?',
            [$tenantId]
        );
        // Non-main aggregates per location.
        $nm = Database::fetchAll(
            "SELECT sbl.location_id,
                    COALESCE(SUM(sbl.quantity),0) AS qty,
                    COALESCE(SUM(ROUND(sbl.quantity * p.cost_price)),0) AS val
             FROM stock_by_location sbl JOIN products p ON p.id = sbl.product_id
             JOIN locations l ON l.id = sbl.location_id
             WHERE sbl.tenant_id = ? AND l.is_main = 0
             GROUP BY sbl.location_id",
            [$tenantId]
        );
        $byLoc = [];
        $sumNmQty = 0; $sumNmVal = 0;
        // Stock in transit is at no location, so Main does not count it either.
        $tr = Database::fetchOne(
            "SELECT COALESCE(SUM(t.quantity),0) AS qty, COALESCE(SUM(ROUND(t.quantity * p.cost_price)),0) AS val
               FROM stock_transfers t JOIN products p ON p.id = t.product_id
              WHERE t.tenant_id = ? AND t.status = 'in_transit'", [$tenantId]
        ) ?: ['qty' => 0, 'val' => 0];
        $sumNmQty += (float)$tr['qty']; $sumNmVal += (int)$tr['val'];
        foreach ($nm as $r) { $byLoc[(int)$r['location_id']] = ['qty' => (float)$r['qty'], 'val' => (int)$r['val']]; $sumNmQty += (float)$r['qty']; $sumNmVal += (int)$r['val']; }

        $rows = [];
        foreach (self::all($tenantId) as $loc) {
            if ((int)$loc['is_main'] === 1) {
                $rows[] = $loc + ['total_qty' => round($totalQty - $sumNmQty, 2), 'total_value' => $totalVal - $sumNmVal];
            } else {
                $a = $byLoc[(int)$loc['id']] ?? ['qty' => 0, 'val' => 0];
                $rows[] = $loc + ['total_qty' => round($a['qty'], 2), 'total_value' => $a['val']];
            }
        }
        return $rows;
    }
}
