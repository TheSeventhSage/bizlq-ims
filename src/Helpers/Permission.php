<?php
/**
 * Permission - Role-Based Access Control checks for the current tenant user (FR-RBAC-05).
 *
 * Backward-compatible & SMB-transparent (INV-1 / FR-RBAC-08): a tenant's original single
 * admin has role='tenant_admin' with role_id NULL and is treated as the OWNER - full access,
 * no role UI, nothing to configure. RBAC only surfaces for Enterprise tenants that create
 * additional users/roles (Tier::feature('rbac')).
 *
 * The Owner role is all-powerful and cannot be constrained here (FR-RBAC-07). Every other
 * user's rights are the union of their role's granted permission keys.
 */
class Permission
{
    private static ?array $cacheKeys = null;   // granted permission keys for the request user
    private static ?bool  $cacheOwner = null;

    /** The current user's role context: role, role_id, role_name, is_system. */
    private static function context(): array
    {
        $uid = $_SESSION['user_id'] ?? null;
        if (!$uid) return ['role' => null, 'role_id' => null, 'role_name' => null, 'is_system' => 0];
        return Database::fetchOne(
            "SELECT u.role, u.role_id, r.name AS role_name, r.is_system
             FROM users u
             LEFT JOIN roles r ON r.id = u.role_id AND r.tenant_id = u.tenant_id
             WHERE u.id = ?",
            [$uid]
        ) ?? ['role' => null, 'role_id' => null, 'role_name' => null, 'is_system' => 0];
    }

    /**
     * Is the current user an Owner? True for the legacy/SMB single admin (role='tenant_admin')
     * and for a user assigned the system 'Owner' role. Owners bypass all permission checks.
     */
    public static function isOwner(): bool
    {
        if (self::$cacheOwner !== null) return self::$cacheOwner;
        $c = self::context();
        $owner = ($c['role'] === 'tenant_admin')
              || ((int)($c['is_system'] ?? 0) === 1 && ($c['role_name'] ?? '') === 'Owner');
        return self::$cacheOwner = $owner;
    }

    /** Granted permission keys for the current user (Owner ⇒ every key). */
    public static function keys(): array
    {
        if (self::$cacheKeys !== null) return self::$cacheKeys;

        if (self::isOwner()) {
            return self::$cacheKeys = array_column(
                Database::fetchAll('SELECT `key` FROM permissions'), 'key'
            );
        }

        $roleId = self::context()['role_id'] ?? null;
        if (!$roleId) return self::$cacheKeys = [];

        return self::$cacheKeys = array_column(
            Database::fetchAll(
                "SELECT p.`key`
                 FROM role_permissions rp
                 JOIN permissions p ON p.id = rp.permission_id
                 WHERE rp.role_id = ? AND rp.tenant_id = ?",
                [$roleId, Tenant::id()]
            ),
            'key'
        );
    }

    /** May the current user perform $key? */
    public static function can(string $key): bool
    {
        return self::isOwner() || in_array($key, self::keys(), true);
    }

    /**
     * Guard a privileged action: 403 (or redirect) + log on denial (FR-RBAC-05). A denial is written
     * to the app log and, for tenants that keep an audit log (Enterprise), to the tenant audit log
     * as `permission.denied` with the key and the URL, so an owner can see who is trying what.
     */
    public static function require(string $key): void
    {
        if (self::can($key)) return;

        self::recordDenial($key);
        if (!headers_sent()) http_response_code(403);
        Flash::error("You don't have permission to do that.");
        redirect('index.php');
    }

    private static ?array $cacheLocations = null;
    private static bool $cacheLocationsSet = false;

    /**
     * The locations the signed-in user may work at (FR-RBAC-06), or null for "all". Null for an Owner,
     * for a user nobody has restricted, and when there is no signed-in user (CLI, tests, the API).
     */
    public static function allowedLocationIds(): ?array
    {
        if (self::$cacheLocationsSet) return self::$cacheLocations;
        self::$cacheLocationsSet = true;
        $uid = $_SESSION['user_id'] ?? null;
        if (!$uid || empty($_SESSION['tenant_id']) || self::isOwner()) return self::$cacheLocations = null;
        $ids = UserModel::locationIds((int)$uid, Tenant::id());
        return self::$cacheLocations = ($ids ?: null);
    }

    /** May the user work at this location? `null` means the default (the Main Location). */
    public static function canUseLocation(?int $locationId, ?int $tenantId = null): bool
    {
        $allowed = self::allowedLocationIds();
        if ($allowed === null) return true;
        $id = $locationId ?: LocationModel::mainId($tenantId);
        return $id !== null && in_array((int)$id, $allowed, true);
    }

    /** Filter a list of location rows down to those the user may use. */
    public static function filterLocations(array $locations): array
    {
        $allowed = self::allowedLocationIds();
        return $allowed === null ? $locations : array_values(array_filter($locations, fn($l) => in_array((int)$l['id'], $allowed, true)));
    }

    /** Record that the current user was refused `$key`. Never throws (audit failures are swallowed). */
    public static function recordDenial(string $key): void
    {
        $uid = $_SESSION['user_id'] ?? '?';
        Logger::error("RBAC denied: user {$uid} lacks '{$key}'");
        if (class_exists('AuditModel')) {
            AuditModel::log('permission.denied', 'permission', null, null, [
                'permission' => $key,
                'method'     => $_SERVER['REQUEST_METHOD'] ?? 'CLI',
                'url'        => $_SERVER['REQUEST_URI'] ?? '',
            ]);
        }
    }

    /** Reset per-request caches (used by tests that switch acting user). */
    public static function flush(): void
    {
        self::$cacheKeys = null;
        self::$cacheOwner = null;
        self::$cacheLocations = null;
        self::$cacheLocationsSet = false;
    }

    /** The full permission catalogue grouped by area, for the role editor UI. */
    public static function catalogue(): array
    {
        $rows = Database::fetchAll('SELECT `key`, `label`, `group` FROM permissions ORDER BY `group`, `id`');
        $grouped = [];
        // The Customers (CRM) group exists only while the integration is on for this business.
        $showCrm = class_exists('Crm') && !empty($_SESSION['tenant_id']) && Crm::tenantEnabled();
        foreach ($rows as $r) {
            if (!$showCrm && str_starts_with($r['key'], 'crm.')) continue;
            $grouped[$r['group']][] = $r;
        }
        return $grouped;
    }
}
