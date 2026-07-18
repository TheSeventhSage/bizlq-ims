<?php
/**
 * BarcodeModel — SKU/barcode identifiers and scan resolution (FR-SKU-01/02).
 * Enterprise-tier, opt-in per product.
 *
 * A barcode MAY carry a `uom_id`, so scanning the carton barcode sells a carton while the
 * bottle barcode sells a bottle — resolve() reports which unit was scanned and the caller
 * converts to base units through UomModel as usual.
 */
class BarcodeModel
{
    public static function forProduct(int $productId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT b.*, u.name AS uom_name, u.factor AS uom_factor
               FROM product_barcodes b
               LEFT JOIN product_uoms u ON u.id = b.uom_id
              WHERE b.product_id = ? AND b.tenant_id = ?
              ORDER BY b.id",
            [$productId, $tenantId]
        );
    }

    /**
     * Resolve a scanned code to a product (FR-SKU-02). Matches a barcode first, then falls back
     * to the product SKU. Returns null when nothing matches, so the caller can say "unknown code"
     * rather than guessing.
     */
    public static function resolve(string $code, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        $code = trim($code);
        if ($code === '') return null;

        $row = Database::fetchOne(
            "SELECT p.id AS product_id, p.name, p.unit, p.selling_price, p.cost_price, p.is_batch_tracked,
                    bc.uom_id, u.name AS uom_name, u.factor AS uom_factor
               FROM product_barcodes bc
               JOIN products p ON p.id = bc.product_id AND p.is_deleted = 0
               LEFT JOIN product_uoms u ON u.id = bc.uom_id
              WHERE bc.tenant_id = ? AND bc.barcode = ?",
            [$tenantId, $code]
        );
        if ($row) return $row;

        // Fall back to the SKU printed on the product itself.
        return Database::fetchOne(
            "SELECT p.id AS product_id, p.name, p.unit, p.selling_price, p.cost_price, p.is_batch_tracked,
                    NULL AS uom_id, NULL AS uom_name, NULL AS uom_factor
               FROM products p
              WHERE p.tenant_id = ? AND p.sku = ? AND p.is_deleted = 0",
            [$tenantId, $code]
        );
    }

    public static function create(int $productId, string $barcode, ?int $uomId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $barcode = trim($barcode);
        if ($barcode === '') return [false, 'Barcode is required.'];
        if (!ProductModel::find($productId, $tenantId)) return [false, 'Product not found.'];
        if (Database::fetchOne('SELECT id FROM product_barcodes WHERE tenant_id = ? AND barcode = ?', [$tenantId, $barcode])) {
            return [false, 'That barcode is already assigned to a product.'];
        }
        if ($uomId && !UomModel::find($uomId, $tenantId)) return [false, 'Unit not found.'];
        Database::query(
            'INSERT INTO product_barcodes (tenant_id, product_id, barcode, uom_id) VALUES (?,?,?,?)',
            [$tenantId, $productId, $barcode, $uomId ?: null]
        );
        return [true, (int)Database::lastInsertId()];
    }

    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        Database::query('DELETE FROM product_barcodes WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }

    /** Set (or clear) a product's SKU. Unique per tenant so it can be scanned unambiguously. */
    public static function setSku(int $productId, string $sku, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $sku = trim($sku);
        if ($sku !== '') {
            $clash = Database::fetchOne(
                'SELECT id FROM products WHERE tenant_id = ? AND sku = ? AND id <> ? AND is_deleted = 0',
                [$tenantId, $sku, $productId]
            );
            if ($clash) return [false, 'Another product already uses that SKU.'];
        }
        Database::query('UPDATE products SET sku = ? WHERE id = ? AND tenant_id = ?',
            [$sku !== '' ? $sku : null, $productId, $tenantId]);
        return [true, ''];
    }
}
