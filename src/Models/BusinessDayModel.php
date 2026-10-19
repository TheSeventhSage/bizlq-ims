<?php
/**
 * BusinessDayModel - tracks the open/closed lifecycle of each business day,
 * scoped per tenant (one record per tenant per calendar date).
 */
class BusinessDayModel
{
    // The open day (it trades past midnight), else today's record.
    public static function today(?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return \Ims\Modules\Day\Day::openRow($tenantId) ?? Database::fetchOne('SELECT * FROM business_days WHERE `date` = ? AND tenant_id = ? LIMIT 1', [date('Y-m-d'), $tenantId]);
    }

    public static function isOpen(?int $tenantId = null): bool
    {
        return \Ims\Modules\Day\Day::openRow($tenantId ?? Tenant::id()) !== null;
    }

    public static function isClosed(?int $tenantId = null): bool
    {
        $row = self::today($tenantId);
        return $row !== null && $row['status'] === 'closed';
    }

    public static function isOpenOn(string $date, ?int $tenantId = null): bool
    {
        return Database::fetchValue('SELECT status FROM business_days WHERE `date` = ? AND tenant_id = ?', [$date, $tenantId ?? Tenant::id()]) === 'open';
    }

    public static function isClosedOn(string $date, ?int $tenantId = null): bool
    {
        return Database::fetchValue('SELECT status FROM business_days WHERE `date` = ? AND tenant_id = ?', [$date, $tenantId ?? Tenant::id()]) === 'closed';
    }

    public static function hasAnyToday(?int $tenantId = null): bool
    {
        return self::today($tenantId) !== null;
    }

    // Opens today; already open is fine, a closed day stays closed.
    public static function openDay(): void
    {
        if (self::isOpen()) return;
        \Ims\Modules\Day\Day::open(Tenant::id(), date('Y-m-d'));
    }

    public static function closeDay(?string $date = null): void
    {
        \Ims\Modules\Day\Day::close(Tenant::id(), $date ?? (string)(self::today()['date'] ?? date('Y-m-d')));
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
               AND `date` < (SELECT MAX(`date`) FROM business_days WHERE tenant_id = ? AND `status` = "open")
             ORDER BY `date` DESC',
            [$tenantId, date('Y-m-d'), $tenantId]
        );
    }
}
