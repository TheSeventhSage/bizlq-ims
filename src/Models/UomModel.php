<?php
/**
 * UomModel - units of measure & conversions (FR-UOM-01). Enterprise-tier, opt-in per product.
 *
 * THE ONE RULE: stock is ALWAYS stored in the product's BASE unit (`products.unit`). An alternate
 * UoM is an entry/display convenience with a `factor` = how many base units it contains
 * (1 Carton = 12 pieces → factor 12). Callers convert to base units at the boundary via
 * toBase() BEFORE touching inventory, so the perpetual ledger, FIFO costing, returns and VAT
 * all keep operating in one consistent unit and need no changes at all.
 *
 * A product with no rows here has no conversions: factor is 1 and behaviour is the SMB baseline.
 */
class UomModel
{
    /** Alternate units defined for a product (the base unit is not stored - it is implicit). */
    public static function forProduct(int $productId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT * FROM product_uoms WHERE product_id = ? AND tenant_id = ? ORDER BY factor',
            [$productId, $tenantId]
        );
    }

    /** Every alternate unit of the business in one query, grouped by product id. */
    public static function allByProduct(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $out = [];
        foreach (Database::fetchAll('SELECT * FROM product_uoms WHERE tenant_id = ? ORDER BY factor', [$tenantId]) as $r) $out[(int)$r['product_id']][] = $r;
        return $out;
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM product_uoms WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    /**
     * Resolve a UoM choice to its conversion factor. Returns 1.0 for "no UoM" (the base unit),
     * for an unknown id, or when the feature is off - so an un-configured caller always gets
     * base-unit behaviour (INV-1).
     */
    public static function factor(?int $uomId, int $productId, ?int $tenantId = null): float
    {
        if (!$uomId) return 1.0;
        if (class_exists('Tier') && !Tier::feature('uom')) return 1.0;
        $tenantId ??= Tenant::id();
        $row = Database::fetchOne(
            'SELECT factor FROM product_uoms WHERE id = ? AND product_id = ? AND tenant_id = ?',
            [$uomId, $productId, $tenantId]
        );
        $f = $row ? (float)$row['factor'] : 1.0;
        return $f > 0 ? $f : 1.0;
    }

    /** Convert a quantity expressed in $uomId into BASE units. */
    public static function toBase(float $qty, ?int $uomId, int $productId, ?int $tenantId = null): float
    {
        return round($qty * self::factor($uomId, $productId, $tenantId), 4);
    }

    public static function create(int $productId, string $name, int|float|string $factor, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $name = trim($name);
        if ($name === '') return [false, 'Unit name is required.'];
        // Whole factors only, so no fractional stock residue (F-060).
        $raw = is_string($factor) ? trim($factor) : (is_int($factor) || (is_float($factor) && floor($factor) == $factor && abs($factor) < 1e7) ? (string)(int)$factor : 'x');
        $factor = preg_match('/^\d{1,7}$/', $raw) ? (int)$raw : 0;
        if ($factor < 2) return [false, 'A unit must hold a whole number of base units, at least 2 (for example a carton of 12). Make the smallest unit you sell the base unit.'];
        $product = ProductModel::find($productId, $tenantId);
        if (!$product) return [false, 'Product not found.'];
        if (strcasecmp($name, (string)$product['unit']) === 0) {
            return [false, "'{$name}' is already the base unit for this product."];
        }
        if (Database::fetchOne('SELECT id FROM product_uoms WHERE product_id = ? AND name = ?', [$productId, $name])) {
            return [false, 'That unit is already defined for this product.'];
        }
        Database::query(
            'INSERT INTO product_uoms (tenant_id, product_id, name, factor) VALUES (?,?,?,?)',
            [$tenantId, $productId, $name, $factor]
        );
        $newId = (int)Database::lastInsertId();
        AuditModel::log('uom.create', 'product', $productId, null, ['unit' => $name, 'factor' => $factor], $tenantId);
        return [true, $newId];
    }

    /**
     * Delete a UoM. Refuses if any sale or PO line already used it - those lines record the factor
     * they were priced at, and the row is still referenced for display (protect history).
     */
    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        if (!self::find($id, $tenantId)) return [false, 'Unit not found.'];
        $used = (int)Database::fetchValue('SELECT COUNT(*) FROM sale_items WHERE uom_id = ? AND tenant_id = ?', [$id, $tenantId])
              + (int)Database::fetchValue('SELECT COUNT(*) FROM po_lines   WHERE uom_id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($used > 0) return [false, "This unit is used on {$used} existing line(s) and cannot be deleted."];
        Database::query('DELETE FROM product_barcodes WHERE uom_id = ? AND tenant_id = ?', [$id, $tenantId]);
        AuditModel::log('uom.delete', 'unit', $id, AuditModel::snap(self::find($id, $tenantId), ['name', 'factor', 'product_id']), null, $tenantId);
        Database::query('DELETE FROM product_uoms WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }

    /** Render a quantity for display in its entry unit, e.g. "2 Carton (24 pieces)". */
    public static function describe(float $baseQty, ?int $uomId, ?float $uomQty, string $baseUnit, ?int $tenantId = null): string
    {
        if (!$uomId || $uomQty === null) {
            return rtrim(rtrim(number_format($baseQty, 2), '0'), '.') . ' ' . $baseUnit;
        }
        $uom = self::find($uomId, $tenantId);
        $unitName = $uom['name'] ?? $baseUnit;
        $q = rtrim(rtrim(number_format((float)$uomQty, 2), '0'), '.');
        $b = rtrim(rtrim(number_format($baseQty, 2), '0'), '.');
        return "{$q} {$unitName} ({$b} {$baseUnit})";
    }
}
