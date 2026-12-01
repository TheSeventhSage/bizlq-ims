<?php
/**
 * CashUpModel - end-of-shift/day cash reconciliation & variance approval (FR-CASH). Enterprise-tier.
 *
 * Expected drawer cash for a date = cash sales + cash AR receipts − cash refunds. The operator
 * enters the counted amount; variance = counted − expected. A variance beyond the tenant's
 * `cash_variance_threshold` requires a `cash.approve` holder to approve/reject before it can be
 * finalized (FR-CASH-03); within threshold the operator self-finalizes. Every decision is recorded
 * in `cash_up_approvals` with actor, timestamp and reason (FR-CASH-04).
 *
 * Location scope: sales are not yet per-location (FR-LOC-04/RECON-07 deferred), so expected cash is
 * computed tenant-wide for the date; `location_id` is retained on the row for when that lands.
 */
class CashUpModel
{
    // Expected drawer cash; receipts count only all-locations.
    public static function expectedCash(string $date, ?int $tenantId = null, ?int $locationId = null): array
    {
        $tenantId ??= Tenant::id();
        [$locSql, $locParams] = self::locationFilter($locationId, $tenantId, 's');
        // Only cash tenders are in the drawer (RV-04).
        $sales = (int)Database::fetchValue(
            "SELECT COALESCE(SUM(p.amount),0) FROM sale_payments p JOIN sales s ON s.id = p.sale_id
              WHERE s.tenant_id = ? AND s.status = 'completed' AND p.method = 'cash' AND s.sale_date = ?{$locSql}",
            array_merge([$tenantId, $date], $locParams)
        );
        $float = (int)((new \Ims\Modules\Settings\SettingsService())->forBusiness($tenantId)->get('cash.opening_float'));
        $drawerExpenses = (int)Database::fetchValue(
            "SELECT COALESCE(SUM(amount),0) FROM expenses WHERE tenant_id = ? AND paid_from = 'drawer' AND expense_date = ?" . str_replace('s.location_id', 'location_id', $locSql),
            array_merge([$tenantId, $date], $locParams)
        );
        $receipts = $locationId ? 0 : (int)Database::fetchValue(
            "SELECT COALESCE(SUM(amount),0) FROM customer_payments
              WHERE tenant_id = ? AND method = 'cash' AND paid_on = ?",
            [$tenantId, $date]
        );
        $refunds = (int)Database::fetchValue(
            "SELECT COALESCE(SUM(r.refund_gross),0) FROM `returns` r JOIN sales s ON s.id = r.sale_id
              WHERE r.tenant_id = ? AND r.refund_method = 'cash' AND r.return_date = ?{$locSql}",
            array_merge([$tenantId, $date], $locParams)
        );
        $moves = \Ims\Modules\Finance\CashMovements::totals($tenantId, $date, $locationId);
        $expected = $float + $sales + $receipts + $moves['pay_in'] - $refunds - $drawerExpenses - $moves['out'];
        return ['float' => $float, 'sales' => $sales, 'receipts' => $receipts, 'pay_ins' => $moves['pay_in'], 'refunds' => $refunds,
                'drawer_expenses' => $drawerExpenses, 'cash_out' => $moves['out'], 'expected' => $expected];
    }

    /** SQL fragment + params restricting a `sales` alias to one location (Main also owns NULL). */
    private static function locationFilter(?int $locationId, int $tenantId, string $alias): array
    {
        if (!$locationId) return ['', []];
        $loc = LocationModel::find($locationId, $tenantId);
        if ($loc && (int)$loc['is_main'] === 1) {
            return [" AND ({$alias}.location_id IS NULL OR {$alias}.location_id = ?)", [$locationId]];
        }
        return [" AND {$alias}.location_id = ?", [$locationId]];
    }

    public static function threshold(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue('SELECT cash_variance_threshold FROM tenants WHERE id = ?', [$tenantId]);
    }

    /** Does this cash-up's variance require manager approval (over threshold)? */
    public static function requiresApproval(array $cashUp, ?int $tenantId = null): bool
    {
        return abs((int)$cashUp['variance']) > self::threshold($tenantId);
    }

    // The last decision sent it back for a fresh count.
    public static function needsRecount(array $cashUp, ?int $tenantId = null): bool
    {
        $tenantId ??= Tenant::id();
        return $cashUp['status'] === 'counted' && Database::fetchValue(
            'SELECT action FROM cash_up_approvals WHERE cash_up_id = ? AND tenant_id = ? ORDER BY id DESC LIMIT 1', [(int)$cashUp['id'], $tenantId]) === 'rejected';
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM cash_ups WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    /**
     * Open (or fetch) the cash-up for a scope. Idempotent per (date, location, shift). While it is
     * still 'open' (not yet counted), the expected figure is refreshed so late sales are included.
     */
    public static function open(string $date, string $shift = 'default', ?int $locationId = null, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $shift = trim($shift) !== '' ? trim($shift) : 'default';
        if ($locationId && !LocationModel::find($locationId, $tenantId)) return [false, null];
        // A user restricted to certain locations cannot open the tenant-wide cash-up or someone else's.
        if (Permission::allowedLocationIds() !== null && ($locationId === null || !Permission::canUseLocation($locationId, $tenantId))) return [false, null];
        $exp = self::expectedCash($date, $tenantId, $locationId);

        $existing = Database::fetchOne(
            'SELECT * FROM cash_ups WHERE tenant_id = ? AND business_date = ? AND shift = ?
              AND ((location_id IS NULL AND ? IS NULL) OR location_id = ?)',
            [$tenantId, $date, $shift, $locationId, $locationId]
        );
        if ($existing) {
            if ($existing['status'] === 'open') {
                Database::query('UPDATE cash_ups SET expected_cash = ? WHERE id = ?', [$exp['expected'], $existing['id']]);
                $existing['expected_cash'] = $exp['expected'];
            }
            return [true, $existing];
        }
        Database::query(
            'INSERT INTO cash_ups (tenant_id, location_id, business_date, shift, expected_cash, status, opened_by)
             VALUES (?,?,?,?,?,"open",?)',
            [$tenantId, $locationId, $date, $shift, $exp['expected'], $_SESSION['user_id'] ?? null]
        );
        return [true, self::find((int)Database::lastInsertId(), $tenantId)];
    }

    /** Record the counted drawer amount → status 'counted', computes variance. */
    public static function recordCount(int $id, int $counted, string $note = '', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $c = self::find($id, $tenantId);
        if (!$c) return [false, 'Cash-up not found.'];
        if (in_array($c['status'], ['approved'], true)) return [false, 'This cash-up is already finalized.'];

        // Recompute expected at count time so it reflects the final day figure.
        $expected = self::expectedCash($c['business_date'], $tenantId, $c['location_id'] ? (int)$c['location_id'] : null)['expected'];
        $variance = $counted - $expected;
        Database::query(
            'UPDATE cash_ups SET expected_cash = ?, counted_cash = ?, variance = ?, note = ?,
                    status = "counted", counted_by = ?, counted_at = NOW()
              WHERE id = ? AND tenant_id = ?',
            [$expected, $counted, $variance, $note ?: null, $_SESSION['user_id'] ?? null, $id, $tenantId]
        );
        return [true, ''];
    }

    /**
     * Finalize a cash-up. $action = 'approved' | 'rejected'. Records the decision + actor in
     * cash_up_approvals (FR-CASH-04). The CALLER (page) enforces that over-threshold decisions are
     * made by a `cash.approve` holder; within-threshold is a self-finalize by the operator.
     * A rejected cash-up returns to 'counted' so it can be recounted.
     */
    public static function decide(int $id, string $action, string $reason = '', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $action = $action === 'rejected' ? 'rejected' : 'approved';
        $c = self::find($id, $tenantId);
        if (!$c) return [false, 'Cash-up not found.'];
        if ($c['status'] === 'open') return [false, 'Enter the counted amount first.'];
        if ($c['status'] === 'approved') return [false, 'This cash-up is already approved.'];

        Database::beginTransaction();
        try {
            $newStatus = $action === 'approved' ? 'approved' : 'counted'; // reject → recountable
            Database::query(
                'UPDATE cash_ups SET status = ?, finalized_at = ' . ($action === 'approved' ? 'NOW()' : 'NULL') .
                ' WHERE id = ? AND tenant_id = ?',
                [$newStatus, $id, $tenantId]
            );
            Database::query(
                'INSERT INTO cash_up_approvals (tenant_id, cash_up_id, action, actor_id, reason)
                 VALUES (?,?,?,?,?)',
                [$tenantId, $id, $action, $_SESSION['user_id'] ?? null, $reason ?: null]
            );
            Database::commit();
            AuditModel::log('cashup.' . $action, 'cash_up', $id,
                ['status' => $c['status']],
                ['status' => $newStatus, 'variance' => $c['variance'], 'reason' => $reason], $tenantId);
            return [true, ''];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Cash-up decision failed: ' . $e->getMessage());
            return [false, 'Could not record the decision.'];
        }
    }

    public static function approvals(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT a.*, u.username AS actor_name
               FROM cash_up_approvals a
               LEFT JOIN users u ON u.id = a.actor_id
              WHERE a.cash_up_id = ? AND a.tenant_id = ?
              ORDER BY a.created_at",
            [$id, $tenantId]
        );
    }

    /** Recent cash-ups for the listing page. */
    public static function all(int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        // A user restricted to certain locations sees only the cash-ups of those locations.
        $allowed = Permission::allowedLocationIds();
        $locSql  = $allowed !== null ? ' AND c.location_id IN (' . implode(',', array_map('intval', $allowed)) . ')' : '';
        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM cash_ups c WHERE c.tenant_id = ?{$locSql}", [$tenantId]);
        $pg    = paginate($total, $page);
        $rows  = Database::fetchAll(
            "SELECT c.*, u.username AS counted_by_name
               FROM cash_ups c
               LEFT JOIN users u ON u.id = c.counted_by
              WHERE c.tenant_id = ?{$locSql}
              ORDER BY c.business_date DESC, c.id DESC
              LIMIT ? OFFSET ?",
            [$tenantId, $pg['perPage'], $pg['offset']]
        );
        return ['data' => $rows, 'pagination' => $pg];
    }
}
