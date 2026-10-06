<?php
/**
 * CostLotModel - FIFO cost lots for accurate COGS (FR-PUR-04/05).
 *
 * Each goods receipt creates a lot (quantity at a unit cost). Sales consume lots oldest-first
 * (FIFO); the consumed cost is the sale's COGS. Consumption is recorded in `sale_cost_lots` so
 * a void restores the exact lots. Enterprise-only - SMB sales never call this and keep using
 * static product cost (INV-1).
 */
class CostLotModel
{
    /** Record a received lot. */
    public static function addLot(int $productId, int $unitCost, float $qty, ?int $grnLineId, ?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        Database::query(
            'INSERT INTO cost_lots (tenant_id, product_id, grn_line_id, unit_cost, quantity_received, quantity_remaining)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$tenantId, $productId, $grnLineId, $unitCost, $qty, $qty]
        );
        return (int)Database::lastInsertId();
    }

    /**
     * Consume $qty of a product FIFO, returning the total cost. Must run inside the sale's
     * transaction - it row-locks the lots (FOR UPDATE). Any quantity beyond available lots is
     * costed at $fallbackCost (kobo per unit; e.g. stock that pre-dates purchasing) and creates no
     * allocation. Returns the total cost in kobo.
     */
    public static function consumeFifo(int $saleId, int $saleItemId, int $productId, float $qty, int $fallbackCost, ?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        $remaining = $qty;
        $totalCost = 0;

        $lots = Database::fetchAll(
            'SELECT id, unit_cost, quantity_remaining FROM cost_lots
             WHERE tenant_id = ? AND product_id = ? AND quantity_remaining > 0
             ORDER BY id ASC FOR UPDATE',
            [$tenantId, $productId]
        );

        foreach ($lots as $lot) {
            if ($remaining <= 0.0000001) break;
            $take = min($remaining, (float)$lot['quantity_remaining']);
            $totalCost += Money::mulQty((int)$lot['unit_cost'], $take);
            Database::query(
                'UPDATE cost_lots SET quantity_remaining = quantity_remaining - ? WHERE id = ?',
                [$take, $lot['id']]
            );
            Database::query(
                'INSERT INTO sale_cost_lots (tenant_id, sale_id, sale_item_id, lot_id, quantity, unit_cost)
                 VALUES (?, ?, ?, ?, ?, ?)',
                [$tenantId, $saleId, $saleItemId, $lot['id'], $take, $lot['unit_cost']]
            );
            $remaining -= $take;
        }

        // Shortfall (no lot available) falls back to the product's static cost.
        if ($remaining > 0.0000001) {
            $totalCost += Money::mulQty($fallbackCost, $remaining);
        }
        return $totalCost;
    }

    /** Restore the lots a sale consumed (on void), then clear its allocations. */
    public static function restoreForSale(int $saleId, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        $allocs = Database::fetchAll(
            'SELECT lot_id, quantity FROM sale_cost_lots WHERE sale_id = ? AND tenant_id = ?',
            [$saleId, $tenantId]
        );
        foreach ($allocs as $a) {
            Database::query(
                'UPDATE cost_lots SET quantity_remaining = quantity_remaining + ? WHERE id = ? AND tenant_id = ?',
                [$a['quantity'], $a['lot_id'], $tenantId]
            );
        }
        Database::query('DELETE FROM sale_cost_lots WHERE sale_id = ? AND tenant_id = ?', [$saleId, $tenantId]);
    }

    /** Total on-hand stock value from remaining lots (for reporting). */
    public static function onHandValue(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
            'SELECT COALESCE(SUM(ROUND(quantity_remaining * unit_cost)), 0) FROM cost_lots WHERE tenant_id = ?',
            [$tenantId]
        );
    }
}
