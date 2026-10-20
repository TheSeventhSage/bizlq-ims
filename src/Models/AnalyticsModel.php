<?php
/**
 * AnalyticsModel - deep financial analytics queries (Pro feature). Every query takes an
 * explicit tenant id and scopes all tables by it.
 */
class AnalyticsModel
{
    /** Per-product performance over a period, ordered by revenue desc. */
    public static function performers(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT p.id, p.name, p.unit, COALESCE(c.name, 'Uncategorised') AS category,
                    SUM(x.rev)              AS total_revenue,
                    SUM(x.cogs)             AS total_cogs,
                    SUM(x.rev - x.cogs)     AS total_gross_profit,
                    SUM(x.qty)              AS total_units_sold,
                    ROUND(SUM(x.rev - x.cogs) / NULLIF(SUM(x.rev),0) * 100, 2) AS margin_pct
             FROM (SELECT si.product_id, si.sale_id, si.line_revenue AS rev, si.line_cogs AS cogs, si.quantity AS qty
                      FROM sale_items si JOIN sales s ON s.id = si.sale_id
                     WHERE si.tenant_id = ? AND s.sale_date BETWEEN ? AND ? AND s.status = 'completed'
                    UNION ALL
                    SELECT rl.product_id, NULL, -rl.line_net, -rl.line_cogs, -rl.quantity
                      FROM return_lines rl JOIN `returns` r ON r.id = rl.return_id
                     WHERE rl.tenant_id = ? AND r.return_date BETWEEN ? AND ?) x
             JOIN products p ON p.id = x.product_id
             LEFT JOIN categories c ON c.id = p.category_id
             GROUP BY x.product_id
             ORDER BY total_revenue DESC",
            [$tenantId, $from, $to, $tenantId, $from, $to]
        );
    }

    /**
     * Products with stock > 0 but zero sales in the period (dead stock). Excludes products
     * created after the window started - a product added mid-window hasn't had the full
     * window to prove itself, so it shouldn't be branded dead stock on day one.
     */
    public static function deadStock(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT p.name, p.unit, c.name AS category,
                    COALESCE(i.quantity,0) AS current_stock,
                    p.cost_price,
                    ROUND(COALESCE(i.quantity,0) * p.cost_price) AS tied_up_value
             FROM products p
             LEFT JOIN categories c ON c.id=p.category_id
             LEFT JOIN inventory i ON i.product_id=p.id AND i.tenant_id=?
             WHERE p.tenant_id=? AND p.is_deleted=0 AND p.created_at <= ?
               AND COALESCE(i.quantity,0) > 0
               AND p.id NOT IN (
                   SELECT DISTINCT si.product_id FROM sale_items si
                   JOIN sales s ON s.id=si.sale_id
                   WHERE si.tenant_id=? AND s.sale_date BETWEEN ? AND ? AND s.status='completed'
               )
             ORDER BY tied_up_value DESC",
            [$tenantId, $tenantId, $from, $tenantId, $from, $to]
        );
    }

    /**
     * Genuine lowest-performers view: the 5 products with the least revenue in the period,
     * including products with ZERO sales (unlike performers(), which inner-joins sale_items
     * and so can only ever show "the worst of whoever happened to sell something"). Excludes
     * products created after the window started, same age guard as deadStock().
     */
    public static function lowestPerformers(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT p.name, p.unit,
                    COALESCE(t.total_revenue,0)      AS total_revenue,
                    COALESCE(t.total_gross_profit,0) AS total_gross_profit,
                    COALESCE(t.total_units_sold,0)   AS total_units_sold
             FROM products p
             LEFT JOIN (
                 SELECT si.product_id,
                        SUM(si.line_revenue)      AS total_revenue,
                        SUM(si.line_gross_profit) AS total_gross_profit,
                        SUM(si.quantity)          AS total_units_sold
                   FROM sale_items si
                   JOIN sales s ON s.id = si.sale_id
                  WHERE si.tenant_id = ? AND s.sale_date BETWEEN ? AND ? AND s.status = 'completed'
                  GROUP BY si.product_id
             ) t ON t.product_id = p.id
             WHERE p.tenant_id = ? AND p.is_deleted = 0 AND p.created_at <= ?
             ORDER BY total_revenue ASC, total_units_sold ASC
             LIMIT 5",
            [$tenantId, $from, $to, $tenantId, $from]
        );
    }

    /** Revenue / profit rolled up by category for the period. */
    public static function categoryBreakdown(int $tenantId, string $from, string $to): array
    {
        return Database::fetchAll(
            "SELECT COALESCE(c.name, 'Uncategorised') AS category,
                    SUM(x.rev)              AS revenue,
                    SUM(x.cogs)             AS cogs,
                    SUM(x.rev - x.cogs)     AS gross_profit,
                    COUNT(DISTINCT x.sale_id) AS sale_count,
                    SUM(x.qty)              AS units_sold
             FROM (SELECT si.product_id, si.sale_id, si.line_revenue AS rev, si.line_cogs AS cogs, si.quantity AS qty
                      FROM sale_items si JOIN sales s ON s.id = si.sale_id
                     WHERE si.tenant_id = ? AND s.sale_date BETWEEN ? AND ? AND s.status = 'completed'
                    UNION ALL
                    SELECT rl.product_id, NULL, -rl.line_net, -rl.line_cogs, -rl.quantity
                      FROM return_lines rl JOIN `returns` r ON r.id = rl.return_id
                     WHERE rl.tenant_id = ? AND r.return_date BETWEEN ? AND ?) x
             JOIN products p ON p.id = x.product_id
             LEFT JOIN categories c ON c.id = p.category_id
             GROUP BY c.id
             ORDER BY gross_profit DESC",
            [$tenantId, $from, $to, $tenantId, $from, $to]
        );
    }
}
