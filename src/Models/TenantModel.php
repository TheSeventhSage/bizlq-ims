<?php
/**
 * TenantModel — platform-level (super-admin) queries over the tenants table.
 *
 * These are NOT tenant-scoped: the super admin operates across all tenants. They are
 * only ever reached behind SuperAdminAuth and must never be called from a tenant
 * page. Plan writes still go exclusively through the webhook / override paths.
 */
class TenantModel
{
    /** Platform-wide KPIs for the super-admin dashboard (FR-SA-07). */
    public static function platformMetrics(): array
    {
        $totalTenants = (int)Database::fetchValue('SELECT COUNT(*) FROM tenants');
        $activePro    = (int)Database::fetchValue(
            "SELECT COUNT(*) FROM tenants
             WHERE plan='pro' AND (plan_expires_at IS NULL OR plan_expires_at >= NOW())"
        );
        $totalRevenue = (float)Database::fetchValue(
            "SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='success'"
        );
        $expiringSoon = (int)Database::fetchValue(
            "SELECT COUNT(*) FROM tenants
             WHERE plan='pro' AND plan_expires_at IS NOT NULL
               AND plan_expires_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 30 DAY)"
        );
        return [
            'total_tenants' => $totalTenants,
            'active_pro'    => $activePro,
            'free'          => max(0, $totalTenants - $activePro),
            'total_revenue' => $totalRevenue,
            'expiring_soon' => $expiringSoon,
        ];
    }

    /**
     * Paginated, searchable tenant directory with per-tenant usage metrics (FR-SA-02).
     * Usage metrics use correlated subqueries so the whole listing is ONE round-trip —
     * no per-tenant follow-up queries (NFR-PERF-02). Paginates at 50 per page.
     */
    public static function directory(array $filters = [], int $page = 1, int $perPage = 50): array
    {
        $where  = [];
        $params = [];

        if (!empty($filters['search'])) {
            $where[]  = 't.business_name LIKE ?';
            $params[] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['plan']) && in_array($filters['plan'], ['free', 'pro'], true)) {
            $where[]  = 't.plan = ?';
            $params[] = $filters['plan'];
        }
        $whereStr = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM tenants t {$whereStr}", $params);
        $pg    = paginate($total, $page, $perPage);

        $rows = Database::fetchAll(
            "SELECT t.*,
                    (SELECT COUNT(*) FROM products p WHERE p.tenant_id=t.id AND p.is_deleted=0) AS product_count,
                    (SELECT COUNT(*) FROM sales s WHERE s.tenant_id=t.id AND s.status='completed') AS sales_count,
                    (SELECT MAX(s.sale_date) FROM sales s WHERE s.tenant_id=t.id AND s.status='completed') AS last_sale_date,
                    (SELECT MAX(u.last_login_at) FROM users u WHERE u.tenant_id=t.id) AS last_login_at
             FROM tenants t
             {$whereStr}
             ORDER BY t.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    public static function find(int $id): ?array
    {
        return Database::fetchOne('SELECT * FROM tenants WHERE id = ?', [$id]);
    }

    /** Payment history for a single tenant (FR-PAY-07), newest first. */
    public static function payments(int $tenantId): array
    {
        return Database::fetchAll(
            'SELECT * FROM payments WHERE tenant_id = ? ORDER BY created_at DESC',
            [$tenantId]
        );
    }

    /**
     * Is the tenant's plan currently effective Pro? (Same rule as Plan::isPro but
     * evaluated for an arbitrary tenant, since the super admin has no tenant session.)
     */
    public static function isProRow(array $tenant): bool
    {
        // Superset ladder: an active Enterprise plan also satisfies Pro (Enterprise ⊇ Pro).
        if (!in_array($tenant['plan'] ?? 'free', ['pro', 'enterprise'], true)) return false;
        if (!empty($tenant['plan_expires_at']) && strtotime($tenant['plan_expires_at']) < time()) return false;
        return true;
    }
}
