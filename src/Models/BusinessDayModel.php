<?php
/**
 * BusinessDayModel - tracks the open/closed lifecycle of each business day,
 * scoped per tenant (one record per tenant per calendar date).
 */
class BusinessDayModel
{
    /** Fetch today's business_days record for the tenant, or null if none exists. */
    public static function today(?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            'SELECT * FROM business_days WHERE `date` = ? AND tenant_id = ? LIMIT 1',
            [date('Y-m-d'), $tenantId]
        );
    }

    /** True if today's record exists and is open. */
    public static function isOpen(?int $tenantId = null): bool
    {
        $row = self::today($tenantId);
        return $row !== null && $row['status'] === 'open';
    }

    /** True if today's record exists and is closed. */
    public static function isClosed(?int $tenantId = null): bool
    {
        $row = self::today($tenantId);
        return $row !== null && $row['status'] === 'closed';
    }

    /** True if a record for the given (possibly past) date exists and is open. */
    public static function isOpenOn(string $date, ?int $tenantId = null): bool
    {
        $tenantId ??= Tenant::id();
        $row = Database::fetchOne(
            'SELECT status FROM business_days WHERE `date` = ? AND tenant_id = ? LIMIT 1',
            [$date, $tenantId]
        );
        return $row !== null && $row['status'] === 'open';
    }

    /** True if any record exists for today, regardless of status. */
    public static function hasAnyToday(?int $tenantId = null): bool
    {
        return self::today($tenantId) !== null;
    }

    /** Open a new business day for today. */
    public static function openDay(): void
    {
        Database::query(
            'INSERT INTO business_days (tenant_id, `date`, `status`, `opened_at`)
             VALUES (?, ?, "open", NOW())
             ON DUPLICATE KEY UPDATE `status`="open", `opened_at`=NOW(), `closed_at`=NULL',
            [Tenant::id(), date('Y-m-d')]
        );
    }

    /** Close a business day (today by default, but any past open date the tenant owns). */
    public static function closeDay(?string $date = null): void
    {
        Database::query(
            'UPDATE business_days
             SET `status`="closed", `closed_at`=NOW()
             WHERE `date` = ? AND tenant_id = ?',
            [$date ?? date('Y-m-d'), Tenant::id()]
        );
    }

    /**
     * FR-RECON-06: prior business days left open (date < today, still 'open'). Surfaced
     * on the dashboard so unclosed days don't silently accumulate and drift.
     */
    public static function unclosedPriorDays(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT `date`, `opened_at` FROM business_days
             WHERE tenant_id = ? AND `status` = "open" AND `date` < ?
             ORDER BY `date` DESC',
            [$tenantId, date('Y-m-d')]
        );
    }
}
