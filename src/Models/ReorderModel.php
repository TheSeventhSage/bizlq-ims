<?php
/**
 * ReorderModel — reorder suggestions from reorder level + sales velocity, and auto-drafting of
 * purchase orders from them (FR-ANALYTICS-01/02). Enterprise-tier.
 *
 * Velocity = units sold over a trailing window / window days (reuses the same avg-daily-sales idea
 * as ProductLifecycleModel). A product is suggested when it is at/below its reorder level OR is
 * projected to stock out within the cover window. Suggested qty tops the product back up to
 * `cover_days` of demand (never negative).
 */
class ReorderModel
{
    private const WINDOW_DAYS = 30;   // trailing window used to measure velocity
    private const COVER_DAYS  = 14;   // reorder enough to cover this many days of demand

    /** Products that need reordering, with velocity and a suggested quantity + preferred supplier. */
    public static function suggestions(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $rows = Database::fetchAll(
            "SELECT p.id, p.name, p.unit, p.reorder_level, p.cost_price,
                    COALESCE(i.quantity, 0) AS current_qty,
                    COALESCE((
                        SELECT SUM(si.quantity) FROM sale_items si
                        JOIN sales s ON s.id = si.sale_id
                        WHERE si.product_id = p.id AND si.tenant_id = p.tenant_id
                          AND s.status = 'completed'
                          AND s.sale_date >= DATE_SUB(CURDATE(), INTERVAL ? DAY)
                    ), 0) AS sold_window
             FROM products p
             LEFT JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
             WHERE p.tenant_id = ? AND p.is_deleted = 0
             ORDER BY p.name",
            [self::WINDOW_DAYS, $tenantId]
        );

        $out = [];
        foreach ($rows as $r) {
            $avgDaily = round((float)$r['sold_window'] / self::WINDOW_DAYS, 4);
            $current  = (float)$r['current_qty'];
            $reorder  = (float)$r['reorder_level'];
            $daysLeft = $avgDaily > 0 ? (int)floor($current / $avgDaily) : null;

            $belowReorder = $reorder > 0 && $current <= $reorder;
            $willStockOut = $daysLeft !== null && $daysLeft <= self::COVER_DAYS;
            if (!$belowReorder && !$willStockOut) continue;

            // Top up to COVER_DAYS of demand, but at least back to the reorder level.
            $target    = max($avgDaily * self::COVER_DAYS, $reorder);
            $suggested = max(0.0, ceil($target - $current));
            if ($suggested <= 0) $suggested = max(1.0, ceil($reorder - $current));

            [$supplierId, $supplierName] = self::preferredSupplier((int)$r['id'], $tenantId);
            $out[] = [
                'product_id'    => (int)$r['id'],
                'name'          => $r['name'],
                'unit'          => $r['unit'],
                'current_qty'   => $current,
                'reorder_level' => $reorder,
                'avg_daily'     => $avgDaily,
                'days_left'     => $daysLeft,
                'suggested_qty' => $suggested,
                'cost_price'    => (float)$r['cost_price'],
                'supplier_id'   => $supplierId,
                'supplier_name' => $supplierName,
                'reason'        => $belowReorder ? 'At/below reorder level' : "~{$daysLeft}d of stock left",
            ];
        }
        return $out;
    }

    /** The supplier this product was most recently ordered from, if any. */
    private static function preferredSupplier(int $productId, int $tenantId): array
    {
        $row = Database::fetchOne(
            "SELECT s.id, s.name
               FROM po_lines pl
               JOIN purchase_orders po ON po.id = pl.po_id
               JOIN suppliers s ON s.id = po.supplier_id
              WHERE pl.product_id = ? AND pl.tenant_id = ? AND s.is_active = 1
              ORDER BY po.id DESC LIMIT 1",
            [$productId, $tenantId]
        );
        return $row ? [(int)$row['id'], $row['name']] : [null, null];
    }

    /**
     * Auto-draft purchase orders from the current suggestions (FR-ANALYTICS-02). Groups lines by
     * preferred supplier; products with no known supplier are skipped and reported back. Returns
     * [createdPoCount, skippedProductCount].
     */
    public static function autoDraft(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $bySupplier = []; $skipped = 0;
        foreach (self::suggestions($tenantId) as $s) {
            if (!$s['supplier_id']) { $skipped++; continue; }
            $bySupplier[$s['supplier_id']][] = [
                'product_id' => $s['product_id'],
                'quantity'   => $s['suggested_qty'],
                'unit_cost'  => $s['cost_price'],
            ];
        }
        $created = 0;
        foreach ($bySupplier as $supplierId => $lines) {
            [$ok, $poId] = PurchaseOrderModel::create((int)$supplierId, 'Auto-drafted from reorder suggestions', null, $lines, $tenantId);
            if ($ok) {
                $created++;
                if (class_exists('AuditModel')) AuditModel::log('reorder.autodraft_po', 'purchase_order', (int)$poId, null, ['lines' => count($lines)], $tenantId);
            }
        }
        return [$created, $skipped];
    }
}
