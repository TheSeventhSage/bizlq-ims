<?php
/**
 * Tier - resolves a tenant's system *shape* (smb|enterprise) and gates every
 * enterprise code path and UI element (FR-TIER-05).
 *
 * Tier is ORTHOGONAL to Plan (FR-TIER, SRS Sec. 2.4): tier is the capability shape,
 * plan is the billing state. A tenant can be Enterprise-in-trial, or a lapsed
 * Enterprise (plan expired) that keeps its Enterprise shape. Billing entitlement
 * stays with Plan::hasAccess(); capability shape is Tier.
 *
 * IMPORTANT (INV-3 / FR-TIER-04): this class is READ-ONLY with respect to tier.
 * The value `tier='enterprise'` is written by exactly ONE code path - the upgrade
 * wizard commit (UpgradeModel::commit). Do not write tier here.
 *
 * INV-1 (additive & non-blocking): when a feature is off, callers must treat the
 * enterprise path as inert. An SMB tenant reaching any enterprise UI/logic gets
 * false from feature() and isEnterprise(), so nothing enterprise renders or runs.
 */
class Tier
{
    /** Enterprise capability keys, each unlocked when tier = enterprise. */
    public const FEATURES = [
        'locations',      // multi-location & transfers (FR-LOC)
        'rbac',           // multi-user + roles (FR-RBAC)
        'purchasing',     // suppliers, POs, GRN, cost lots (FR-PUR)
        'customers',      // customers, credit, invoicing (FR-CUST)
        'returns',        // returns & credit notes (FR-RET)
        'tax',            // tax classes & discounts (FR-TAX)
        'uom',            // units of measure (FR-UOM)
        'batches',        // batch/expiry tracking (FR-BATCH)
        'barcodes',       // SKU/barcodes (FR-SKU)
        'cash_up',        // cash-up & variance approval (FR-CASH)
        'audit',          // tenant audit log (FR-AUDIT)
        'api',            // tenant REST API (FR-API)
    ];

    /** The current tenant's tier/eligibility row, with safe defaults. */
    private static function row(): array
    {
        return Database::fetchOne(
            'SELECT tier, enterprise_eligible, tier_activated_at FROM tenants WHERE id = ?',
            [Tenant::id()]
        ) ?? ['tier' => 'smb', 'enterprise_eligible' => 0, 'tier_activated_at' => null];
    }

    /** Current tier: 'smb' (default) or 'enterprise'. */
    public static function current(): string
    {
        return self::row()['tier'] ?? 'smb';
    }

    public static function isEnterprise(): bool
    {
        return self::current() === 'enterprise';
    }

    /**
     * Is the tenant allowed to open the upgrade wizard? Eligible (self-serve or
     * super-admin grant) AND not already Enterprise. Eligibility alone never means
     * "is enterprise" - it only unlocks the wizard (FR-TIER-02).
     */
    public static function isEligible(): bool
    {
        $r = self::row();
        return (int)($r['enterprise_eligible'] ?? 0) === 1 && ($r['tier'] ?? 'smb') !== 'enterprise';
    }

    /**
     * Gate a single enterprise capability. Every enterprise feature is on for an
     * Enterprise tenant and off for an SMB tenant (INV-1). Unknown keys are off.
     */
    public static function feature(string $key): bool
    {
        return self::isEnterprise() && in_array($key, self::FEATURES, true);
    }

    // ── Row variants (super-admin has no tenant session) ─────────────────────────
    public static function isEnterpriseRow(array $tenant): bool
    {
        return ($tenant['tier'] ?? 'smb') === 'enterprise';
    }

    public static function isEligibleRow(array $tenant): bool
    {
        return (int)($tenant['enterprise_eligible'] ?? 0) === 1
            && ($tenant['tier'] ?? 'smb') !== 'enterprise';
    }
}
