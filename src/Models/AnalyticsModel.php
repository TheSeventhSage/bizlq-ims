<?php
/**
 * AnalyticsModel — deep financial analytics queries (Pro feature). Every query takes an
 * explicit tenant id and scopes all tables by it.
 */
class AnalyticsModel
{
    /** Per-product performance over a period, ordered by revenue desc. */
    public static function performers(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT p.id, p.name, p.unit, c.name AS category,
                    SUM(si.line_revenue)      AS total_revenue,
                    SUM(si.line_cogs)         AS total_cogs,
                    SUM(si.line_gross_profit) AS total_gross_profit,
                    SUM(si.quantity)          AS total_units_sold,
                    ROUND(SUM(si.line_gross_profit) / NULLIF(SUM(si.line_revenue),0) * 100, 2) AS margin_pct
             FROM sale_items si
             JOIN sales s ON s.id = si.sale_id
             JOIN products p ON p.id = si.product_id
             JOIN categories c ON c.id = p.category_id
             WHERE si.tenant_id = ? AND s.sale_date BETWEEN ? AND ? AND s.status = 'completed'
             GROUP BY si.product_id
             ORDER BY total_revenue DESC",
            [$tenantId, $from, $to]
        );
    }

    /** Products with stock > 0 but zero sales in the period (dead stock). */
    public static function deadStock(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT p.name, p.unit, c.name AS category,
                    COALESCE(i.quantity,0) AS current_stock,
                    p.cost_price,
                    COALESCE(i.quantity,0) * p.cost_price AS tied_up_value
             FROM products p
             LEFT JOIN categories c ON c.id=p.category_id
             LEFT JOIN inventory i ON i.product_id=p.id AND i.tenant_id=?
             WHERE p.tenant_id=? AND p.is_deleted=0
               AND COALESCE(i.quantity,0) > 0
               AND p.id NOT IN (
                   SELECT DISTINCT si.product_id FROM sale_items si
                   JOIN sales s ON s.id=si.sale_id
                   WHERE si.tenant_id=? AND s.sale_date BETWEEN ? AND ? AND s.status='completed'
               )
             ORDER BY tied_up_value DESC",
            [$tenantId, $tenantId, $tenantId, $from, $to]
        );
    }

    /** Revenue / profit rolled up by category for the period. */
    public static function categoryBreakdown(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT c.name AS category,
                    SUM(si.line_revenue)      AS revenue,
                    SUM(si.line_cogs)         AS cogs,
                    SUM(si.line_gross_profit) AS gross_profit,
                    COUNT(DISTINCT s.id)      AS sale_count,
                    SUM(si.quantity)          AS units_sold
             FROM sale_items si
             JOIN sales s ON s.id=si.sale_id
             JOIN products p ON p.id=si.product_id
             JOIN categories c ON c.id=p.category_id
             WHERE si.tenant_id=? AND s.sale_date BETWEEN ? AND ? AND s.status='completed'
             GROUP BY c.id
             ORDER BY gross_profit DESC",
            [$tenantId, $from, $to]
        );
    }
}
