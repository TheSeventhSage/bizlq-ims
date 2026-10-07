<?php
/**
 * Crm - configuration and switches for the customer-sync integration (docs/CRM-INTEGRATION-PLAN.md Sec. 9.2).
 *
 * Two switches gate every touch point, so with them off the IMS behaves exactly as it did before:
 *   INTEGRATION_ENABLED   config constant, default false: the whole integration
 *   tenants.crm_enabled   per business, default 0
 * Everything here reads constants with a default, so a config.php written before the integration existed keeps working.
 */
class Crm
{
    /** The shared client name the CRM signs as. */
    public const PEER = 'crm';

    /** The integration is installed and switched on for this environment. */
    public static function enabled(): bool
    {
        return defined('INTEGRATION_ENABLED') && INTEGRATION_ENABLED === true;
    }

    private static array $tenantCache = [];

    /** The integration is on for this business: the environment switch and the business switch. */
    public static function tenantEnabled(?int $tenantId = null): bool
    {
        if (!self::enabled()) return false;
        $tenantId ??= !empty($_SESSION['tenant_id']) ? (int)$_SESSION['tenant_id'] : 0;
        if ($tenantId <= 0) return false;
        if (!array_key_exists($tenantId, self::$tenantCache)) {
            self::$tenantCache[$tenantId] = (int)Database::fetchValue('SELECT crm_enabled FROM tenants WHERE id = ?', [$tenantId]) === 1;
        }
        return self::$tenantCache[$tenantId];
    }

    /** Forget cached per-tenant switches (tests flip them; so does the enable tool). */
    public static function flush(): void
    {
        self::$tenantCache = [];
    }

    /** Key id => secret for every key accepted from the CRM (several during a rotation). */
    public static function keys(): array
    {
        return defined('INTEGRATION_KEYS') && is_array(INTEGRATION_KEYS) ? INTEGRATION_KEYS : [];
    }

    public static function activeKeyId(): string
    {
        return defined('INTEGRATION_KEY_ID') ? (string)INTEGRATION_KEY_ID : 'k1';
    }

    public static function crmUrl(): ?string
    {
        return defined('CRM_URL') && CRM_URL !== '' ? rtrim((string)CRM_URL, '/') : null;
    }

    /** Where an authorization code may be sent for a client: exact match, nothing else. */
    public static function ssoRedirectAllowed(string $client, string $uri): bool
    {
        if ($client !== self::PEER) return false;
        $allowed = defined('SSO_REDIRECT_URIS') && is_array(SSO_REDIRECT_URIS)
            ? (SSO_REDIRECT_URIS[$client] ?? [])
            : (self::crmUrl() ? [self::crmUrl() . '/sso/callback.php'] : []);
        return in_array($uri, $allowed, true);
    }

    /** Where sign-out may send the browser afterwards: exact match against the allowlist. */
    public static function logoutReturnAllowed(string $url): bool
    {
        $allowed = defined('LOGOUT_RETURN_ALLOW') && is_array(LOGOUT_RETURN_ALLOW)
            ? LOGOUT_RETURN_ALLOW
            : (self::crmUrl() ? [self::crmUrl() . '/login.php?signed_out=1'] : []);
        return $url !== '' && in_array($url, $allowed, true);
    }

    /** How long feed rows are kept (Sec. 4.6). Never below the minimum, whatever the configuration says. */
    public static function retentionDays(): int
    {
        $set = defined('FEED_RETENTION_DAYS') ? (int)FEED_RETENTION_DAYS : 30;
        return max($set, self::minRetentionDays());
    }

    /** The smallest safe retention: strictly more than the CRM backup interval plus the margin. */
    public static function minRetentionDays(): int
    {
        $interval = defined('CRM_BACKUP_INTERVAL_DAYS') ? (int)CRM_BACKUP_INTERVAL_DAYS : 1;
        $margin   = defined('FEED_RETENTION_MARGIN_DAYS') ? (int)FEED_RETENTION_MARGIN_DAYS : 7;
        return max($interval, 1) + max($margin, 0) + 1;
    }

    /** A message when the configured retention is below the safe minimum, else null. */
    public static function retentionWarning(): ?string
    {
        $set = defined('FEED_RETENTION_DAYS') ? (int)FEED_RETENTION_DAYS : 30;
        $min = self::minRetentionDays();
        return $set < $min
            ? "FEED_RETENTION_DAYS is {$set}, below the safe minimum of {$min} (CRM backup interval plus margin). The feed is kept {$min} days instead."
            : null;
    }

    /** Answer a request to an internal URL with a plain 404 before anything touches the database. */
    public static function notFound(): never
    {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        exit;
    }
}
