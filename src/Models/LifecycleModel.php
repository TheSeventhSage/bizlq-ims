<?php
/**
 * ProductLifecycleModel - per-product analytics (Pro feature). All queries take an
 * explicit tenant id and scope every table by it.
 */
class ProductLifecycleModel
{
    public static function summary(int $tenantId, int $productId, string $productCreatedAt): array
    {
        $totalStocked = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(quantity),0) FROM stock_movements
             WHERE tenant_id=? AND product_id=? AND quantity > 0",
            [$tenantId, $productId]
        );
        $totalSold = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(si.quantity),0) FROM sale_items si
             JOIN sales s ON s.id=si.sale_id
             WHERE si.tenant_id=? AND si.product_id=? AND s.status='completed'",
            [$tenantId, $productId]
        );
        $revenue = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(line_revenue),0) FROM sale_items si
             JOIN sales s ON s.id=si.sale_id
             WHERE si.tenant_id=? AND si.product_id=? AND s.status='completed'",
            [$tenantId, $productId]
        );
        $cogs = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(line_cogs),0) FROM sale_items si
             JOIN sales s ON s.id=si.sale_id
             WHERE si.tenant_id=? AND si.product_id=? AND s.status='completed'",
            [$tenantId, $productId]
        );
        // "First stocked" means when the product was added to the catalog (products.created_at),
        // not its first stock_movements row - a product created with 0 initial stock can otherwise
        // sit for days before its first real movement, which used to make an existing product look
        // like it was "just stocked today" the moment that movement finally landed.
        $firstStocked   = $productCreatedAt;
        $daysSinceFirst = max(1, (int)ceil((time() - strtotime($firstStocked)) / 86400));
        $avgDailySales  = round($totalSold / $daysSinceFirst, 2);
        $currentQty     = (float)Database::fetchValue(
            "SELECT COALESCE(quantity,0) FROM inventory WHERE tenant_id=? AND product_id=?",
            [$tenantId, $productId]
        );
        $daysToStockOut = $avgDailySales > 0
            ? ceil($currentQty / $avgDailySales)
            : null;
        $grossProfit = $revenue - $cogs;

        return compact(
            'totalStocked','totalSold','revenue','cogs','grossProfit',
            'firstStocked','avgDailySales','currentQty','daysToStockOut','daysSinceFirst'
        );
    }

    public static function dailyTimeline(int $tenantId, int $productId, int $page = 1): array
    {
        $total = (int)Database::fetchValue(
            "SELECT COUNT(DISTINCT record_date) FROM opening_stock_records
             WHERE tenant_id=? AND product_id=?",
            [$tenantId, $productId]
        );
        $pg = paginate($total, $page, 30);

        $rows = Database::fetchAll(
            "SELECT
               o.record_date AS date,
               o.quantity_recorded AS opening_qty,
               COALESCE(
                 (SELECT SUM(si.quantity)
                  FROM sale_items si JOIN sales s ON s.id=si.sale_id
                  WHERE si.tenant_id=? AND si.product_id=? AND s.sale_date=o.record_date
                    AND s.status='completed'), 0
               ) AS units_sold,
               COALESCE(
                 (SELECT SUM(sm.quantity)
                  FROM stock_movements sm
                  WHERE sm.tenant_id=? AND sm.product_id=? AND DATE(sm.created_at)=o.record_date
                    AND sm.movement_type='adjustment'), 0
               ) AS adjustments,
               COALESCE(cs.physical_quantity, NULL) AS closing_qty,
               COALESCE(cs.variance, NULL) AS variance
             FROM opening_stock_records o
             LEFT JOIN closing_stock_records cs
               ON cs.tenant_id=o.tenant_id AND cs.product_id=o.product_id
               AND cs.record_date=o.record_date
             WHERE o.tenant_id=? AND o.product_id=?
             ORDER BY o.record_date DESC
             LIMIT ? OFFSET ?",
            [
                $tenantId, $productId,
                $tenantId, $productId,
                $tenantId, $productId,
                $pg['perPage'], $pg['offset']
            ]
        );
        return ['data' => $rows, 'pagination' => $pg];
    }
}
