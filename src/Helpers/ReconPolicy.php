<?php
/**
 * ReconPolicy - the single source of truth for a tenant's reconciliation operating model
 * (FR-RECON-10/11). See docs/BUSINESS-DAY-MODEL.md.
 *
 * Two modes, chosen per tenant (the day.mode setting):
 *
 *   'daily'      - the SMB default. The existing open→trade→count→close lifecycle: sales require an
 *                  open business day, and a sale can't be voided once *today's* day is closed. This
 *                  is byte-identical to pre-Phase-8 behaviour (INV-1).
 *
 *   'continuous' - Enterprise only. Trading is never blocked by a day. Backdated mutation (void,
 *                  return, adjustment) is instead frozen by a tenant-level `period_lock_date`
 *                  (FR-RECON-11) - the period-lock replaces the closed-day guard.
 *
 * Every existing caller keeps working: a 'daily' tenant gets exactly the old answers, funnelled
 * through here so there is one place that knows the rule. SMB tenants are always 'daily'.
 */
class ReconPolicy
{
    private static function row(?int $tenantId): array
    {
        $tenantId ??= Tenant::id();
        $row = Database::fetchOne('SELECT period_lock_date FROM tenants WHERE id = ?', [$tenantId]) ?? ['period_lock_date' => null];
        return $row + ['operating_mode' => \Ims\Modules\Settings\SettingsService::valueOf($tenantId, 'day.mode')];
    }

    /** The tenant's operating mode. 'continuous' only ever applies to an Enterprise tenant. */
    public static function mode(?int $tenantId = null): string
    {
        $mode = self::row($tenantId)['operating_mode'] ?? 'daily';
        if ($mode === 'continuous' && class_exists('Tier')) {
            // Defence in depth: continuous is an Enterprise capability. If a tenant somehow lost
            // Enterprise shape, fall back to the safe daily lifecycle.
            $tier = Database::fetchValue('SELECT tier FROM tenants WHERE id = ?', [$tenantId ?? Tenant::id()]);
            if ($tier !== 'enterprise') return 'daily';
        }
        return in_array($mode, ['continuous', 'auto'], true) ? $mode : 'daily';
    }

    public static function isManual(?int $tenantId = null): bool
    {
        return self::mode($tenantId) === 'daily';
    }

    public static function isContinuous(?int $tenantId = null): bool
    {
        return self::mode($tenantId) === 'continuous';
    }

    public static function periodLockDate(?int $tenantId = null): ?string
    {
        return self::row($tenantId)['period_lock_date'] ?: null;
    }

    /**
     * May a sale be recorded right now?
     *   daily      → only while today's business day is open (the original gate).
     *   continuous → always (operations are never blocked).
     */
    public static function salesAllowed(?int $tenantId = null): bool
    {
        if (!self::isManual($tenantId)) return true;
        return BusinessDayModel::isOpen($tenantId);
    }

    /** A human reason when salesAllowed() is false (daily mode only). */
    public static function salesBlockedReason(): string
    {
        return 'No active business day. Open the day from the dashboard before recording sales.';
    }

    /**
     * Is a mutation dated $date frozen (may NOT be voided / returned / adjusted)?
     *   daily      → today's day being closed freezes today's sales (original FR-RECON-03 guard).
     *   continuous → any date on or before the period lock is frozen (FR-RECON-11).
     * $date is the sale's/movement's own date (defaults to today).
     */
    public static function isLocked(?string $date = null, ?int $tenantId = null): bool
    {
        $date ??= date('Y-m-d');
        if (self::isContinuous($tenantId)) {
            $lock = self::periodLockDate($tenantId);
            return $lock !== null && $date <= $lock;
        }
        // Daily: the day of that date is closed.
        return BusinessDayModel::isClosedOn($date, $tenantId);
    }

    /** A human reason when isLocked() is true, tailored to the mode. */
    public static function lockedReason(?int $tenantId = null): string
    {
        if (self::isContinuous($tenantId)) {
            $lock = self::periodLockDate($tenantId);
            return 'That date is within a locked period (on or before ' . e((string)$lock) . '). '
                 . 'Post a dated adjustment in the current period instead.';
        }
        return 'The business day is closed. Post an adjustment (or reopen the day) instead of voiding.';
    }
}
