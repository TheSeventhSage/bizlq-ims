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
    // Having the left ability includes those on the right (plan 3.5).
    public const IMPLIES = [
        'products.manage'  => ['products.view'],
        'stock.adjust'     => ['stock.view'],
        'stock.count'      => ['stock.view'],
        'stock.receive'    => ['stock.view'],
        'transfers.manage' => ['stock.view'],
        'customers.manage' => ['customers.view', 'customers.create'],
        'customers.create' => ['customers.view'],
        'expenses.manage'  => ['expenses.record'],
        'cash.approve'     => ['cash.count'],
        'financials.view'  => ['reports.view'],
        'crm.manage'       => ['crm.view'],
        'credit.override'  => ['credit.sell'],
    ];

    // Old key names still checked by old pages, mapped to the new abilities.
    public const ALIASES = ['inventory.manage' => 'stock.adjust', 'day.manage' => 'day.open'];

    private static ?array $cacheKeys = null;   // granted permission keys for the request user
    private static ?array $cacheLimits = null;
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

        $rows = Database::fetchAll(
            "SELECT p.`key`, rp.limits
             FROM role_permissions rp
             JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ? AND rp.tenant_id = ?",
            [$roleId, Tenant::id()]
        );
        self::$cacheLimits = [];
        foreach ($rows as $r) if ($r['limits'] !== null) self::$cacheLimits[$r['key']] = json_decode((string)$r['limits'], true);
        return self::$cacheKeys = self::expand(array_column($rows, 'key'));
    }

    /** @param list<string> $keys @return list<string> keys plus everything they imply */
    public static function expand(array $keys): array
    {
        $set = [];
        $queue = $keys;
        while ($queue) {
            $k = array_pop($queue);
            if (isset($set[$k])) continue;
            $set[$k] = true;
            foreach (self::IMPLIES[$k] ?? [] as $i) $queue[] = $i;
        }
        return array_keys($set);
    }

    // The role's limit for an ability; null means none (the Owner).
    public static function limit(string $key): ?array
    {
        if (self::isOwner()) return null;
        self::keys();
        return self::$cacheLimits[$key] ?? null;
    }

    /** May the current user perform $key? */
    public static function can(string $key): bool
    {
        if (self::isOwner()) return true;
        $keys = self::keys();
        return in_array($key, $keys, true) || (isset(self::ALIASES[$key]) && in_array(self::ALIASES[$key], $keys, true));
    }

    /** @param list<string> $keys may the user do any one of these? */
    public static function canAny(array $keys): bool
    {
        foreach ($keys as $k) if (self::can($k)) return true;
        return false;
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
        self::refuse();
    }

    // A real 403 page inside the app shell (F-047), then stop.
    public static function refuse(): never
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) http_response_code(403);
        if (function_exists('renderView') || is_file(VIEW_PATH . '/view_helper.php')) {
            require_once VIEW_PATH . '/view_helper.php';
            $content = '<div class="max-w-lg mx-auto mt-16 text-center"><h2 class="text-xl font-bold text-ink">You do not have permission for this</h2>'
                     . '<p class="mt-2 text-sm text-ink-2">Ask the business owner if you need it. The attempt has been recorded.</p>'
                     . '<p class="mt-6"><a class="text-primary font-semibold" href="index.php">Back to the dashboard</a></p></div>';
            renderView('', ['pageTitle' => 'Not allowed', 'content' => $content]);
        } else {
            echo 'You do not have permission for this.';
        }
        exit;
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
        self::$cacheLimits = null;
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
            if (isset(self::ALIASES[$r['key']])) continue;   // old names are not offered any more
            $grouped[$r['group']][] = $r;
        }
        return $grouped;
    }
}
