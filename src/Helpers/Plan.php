<?php
/**
 * Plan - resolves and enforces a tenant's subscription tier (FR-PLAN-01/02).
 *
 * IMPORTANT (FR-PLAN constraints / NFR-MAINT-02): plan='pro' may ONLY be set by
 * two code paths in the entire codebase:
 *   1. The Paystack webhook handler (public/webhooks/paystack.php) on a verified
 *      charge.success event.
 *   2. The super admin override toggle (public/superadmin/tenant_detail.php).
 * No other code path may write to tenants.plan. Do not add a third path. This class
 * is read-only with respect to plan state - it never writes.
 */
class Plan
{
    /**
     * Effective Pro access. The paid ladder is a superset (Trial → Pro → Enterprise), so an
     * active **Enterprise** plan also satisfies Pro (Enterprise ⊇ Pro). A past expiry downgrades
     * effective access (FR-PLAN-05); a NULL expiry means no expiry (e.g. super-admin override).
     */
    public static function isPro(): bool
    {
        $t = Tenant::plan();
        if (!in_array($t['plan'] ?? 'free', ['pro', 'enterprise'], true)) return false;
        if ($t['plan_expires_at'] && strtotime($t['plan_expires_at']) < time()) return false;
        return true;
    }

    /** Effective (unexpired) Enterprise plan - the top billing level. */
    public static function isEnterprisePlan(): bool
    {
        $t = Tenant::plan();
        if (($t['plan'] ?? 'free') !== 'enterprise') return false;
        if ($t['plan_expires_at'] && strtotime($t['plan_expires_at']) < time()) return false;
        return true;
    }

    /** Effective billing level: 'enterprise' | 'pro' | 'free' (trial counts as free here). */
    public static function level(): string
    {
        if (self::isEnterprisePlan()) return 'enterprise';
        if (self::isPro()) return 'pro';
        return 'free';
    }

    // Staff of an expired business get a plain notice.
    public static function endedForStaff(): never
    {
        if (!headers_sent()) http_response_code(402);
        require_once VIEW_PATH . '/view_helper.php';
        $content = '<div class="max-w-lg mx-auto mt-16 text-center"><h2 class="text-xl font-bold text-ink">This business&rsquo;s plan has ended</h2>'
                 . '<p class="mt-2 text-sm text-ink-2">Ask the business owner to renew it. Your work is kept and will be here when they do.</p></div>';
        renderView('', ['pageTitle' => 'Plan ended', 'content' => $content]);
        exit;
    }

    public static function requirePro(): void
    {
        if (!self::isPro()) {
            redirect('upgrade.php');
        }
    }

    /**
     * True while a non-Pro tenant is still inside its free trial window. The trial is
     * NOT Pro - it does not unlock Pro-gated pages (requirePro stays strict); it only
     * grants access to the core app under the hard paywall.
     */
    public static function inTrial(): bool
    {
        if (self::isPro()) return false;
        $t = Tenant::plan();
        return !empty($t['trial_ends_at']) && strtotime($t['trial_ends_at']) > time();
    }

    /** May this tenant use the app at all? Pro OR an active trial. Powers the paywall gate. */
    public static function hasAccess(): bool
    {
        return self::isPro() || self::inTrial();
    }

    /**
     * The access state of ANY tenant row, with no session: 'active' (Pro or Enterprise, unexpired), 'trial' (inside the
     * free trial) or 'expired'. Same rules as isPro/inTrial/hasAccess, for callers that act for a tenant they are not
     * signed in as (the identity the CRM asks for).
     */
    public static function accessOf(array $t, ?int $now = null): string
    {
        $now ??= time();
        if (in_array($t['plan'] ?? 'free', ['pro', 'enterprise'], true) && (empty($t['plan_expires_at']) || strtotime($t['plan_expires_at']) >= $now)) return 'active';
        if (!empty($t['trial_ends_at']) && strtotime($t['trial_ends_at']) > $now) return 'trial';
        return 'expired';
    }

    /** Whole days left in the trial, or null if there is no trial window. */
    public static function trialDaysLeft(): ?int
    {
        $t = Tenant::plan();
        if (empty($t['trial_ends_at'])) return null;
        $secs = strtotime($t['trial_ends_at']) - time();
        return $secs > 0 ? (int)ceil($secs / 86400) : 0;
    }
}
