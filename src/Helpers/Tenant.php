<?php
/**
 * Tenant - resolves the current tenant context from the session.
 *
 * This is the single source of truth for "which tenant am I?" (NFR-MAINT-01).
 * Every tenant-scoped model query funnels its tenant_id through Tenant::id(),
 * either directly or via an optional $tenantId override parameter that defaults
 * to Tenant::id() (used by the super-admin read-only drill-in views, which run
 * with no tenant session of their own).
 */
class Tenant
{
    /**
     * The authenticated tenant's id, stored at login (FR-TEN-04).
     *
     * @throws RuntimeException when called outside a tenant session - this is a
     *         deliberate fail-closed: a missing tenant context must never silently
     *         resolve to "all tenants".
     */
    public static function id(): int
    {
        // Routed requests and jobs carry the business in their Context.
        $ctx = CurrentContext::get();
        if ($ctx !== null && $ctx->businessId !== null) return $ctx->businessId;
        if (empty($_SESSION['tenant_id'])) {
            throw new RuntimeException('No tenant context in session.');
        }
        return (int)$_SESSION['tenant_id'];
    }

    /** The current tenant's plan row, falling back to a free default. */
    public static function plan(): array
    {
        return Database::fetchOne(
            'SELECT plan, plan_expires_at, trial_ends_at FROM tenants WHERE id = ?',
            [self::id()]
        ) ?? ['plan' => 'free', 'plan_expires_at' => null, 'trial_ends_at' => null];
    }
}
