<?php
/**
 * RoleModel - tenant roles as named permission sets (FR-RBAC-04).
 *
 * Built-in system roles (Owner/Manager/Cashier/Accountant) are seeded per tenant when
 * Enterprise activates; tenants may add custom roles. Owner is all-powerful, unique and
 * non-deletable (FR-RBAC-07) - enforced here and in UserModel.
 */
class RoleModel
{
    /** name => [description, permission keys | '*' for all]. */
    public const SYSTEM_ROLES = [
        'Owner'      => ['Full, unrestricted access to the whole business.', '*'],
        'Manager'    => ['Runs the business day to day; no billing, users, settings or API keys.', [
            'products.view','products.manage','prices.manage',
            'stock.view','stock.adjust','stock.count','stock.receive','transfers.manage',
            'day.open','day.close',
            'sales.record','sales.view_all','sales.void','sales.discount','sales.price_override','sales.below_cost',
            'returns.create','returns.writeoff',
            'customers.view','customers.create','customers.manage','payments.record','credit.sell','credit.override',
            'orders.manage','orders.settings',
            'cash.count','cash.approve','expenses.record','expenses.manage','financials.view','reports.view',
            'purchasing.manage','suppliers.manage','tax.manage','audit.view','locations.manage',
            'crm.view','crm.manage','crm.export',
        ]],
        'Cashier'    => ['Sells at the till, opens and closes the day, counts their drawer.', [
            'sales.record','customers.view','customers.create','credit.sell','cash.count',
            'day.open','day.close','stock.view','products.view','crm.view','orders.manage',
        ]],
        'Accountant' => ['Money, reports, expenses and customer payments; does not sell.', [
            'financials.view','reports.view','expenses.manage','customers.manage','payments.record',
            'cash.approve','sales.view_all','stock.view',
        ]],
    ];

    // Default limits; the Owner can change them per role.
    public const SYSTEM_LIMITS = [
        'Manager' => ['sales.discount' => ['max_pct' => 10], 'sales.price_override' => ['max_pct' => 10]],
    ];

    /** Create/refresh the built-in roles for a tenant. Idempotent. Returns name => role_id. */
    public static function ensureSystemRoles(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $allKeys = array_column(Database::fetchAll('SELECT `key` FROM permissions'), 'key');
        $ids = [];
        foreach (self::SYSTEM_ROLES as $name => [$desc, $keys]) {
            $existing = Database::fetchOne(
                'SELECT id FROM roles WHERE tenant_id = ? AND name = ?', [$tenantId, $name]
            );
            if ($existing) {
                $roleId = (int)$existing['id'];
            } else {
                Database::query(
                    'INSERT INTO roles (tenant_id, name, is_system, description) VALUES (?, ?, 1, ?)',
                    [$tenantId, $name, $desc]
                );
                $roleId = (int)Database::lastInsertId();
            }
            self::setPermissions($roleId, $keys === '*' ? $allKeys : $keys, $tenantId, self::SYSTEM_LIMITS[$name] ?? []);
            Database::query('UPDATE roles SET description = ? WHERE id = ?', [$desc, $roleId]);
            $ids[$name] = $roleId;
        }
        return $ids;
    }

    /** Replace a role's permission grants with $keys; $limits is key => limit array. */
    public static function setPermissions(int $roleId, array $keys, ?int $tenantId = null, array $limits = []): void
    {
        $tenantId ??= Tenant::id();
        Database::query('DELETE FROM role_permissions WHERE role_id = ? AND tenant_id = ?', [$roleId, $tenantId]);
        if (!$keys) return;
        $perms = Database::fetchAll('SELECT id, `key` FROM permissions');
        $byKey = array_column($perms, 'id', 'key');
        foreach (array_unique($keys) as $k) {
            if (isset($byKey[$k])) {
                Database::query(
                    'INSERT IGNORE INTO role_permissions (tenant_id, role_id, permission_id, limits) VALUES (?, ?, ?, ?)',
                    [$tenantId, $roleId, $byKey[$k], isset($limits[$k]) ? json_encode($limits[$k]) : null]
                );
            }
        }
    }

    /** All roles for the tenant, with user + permission counts. */
    public static function all(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT r.*,
                    (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.tenant_id = r.tenant_id) AS user_count,
                    (SELECT COUNT(*) FROM role_permissions rp WHERE rp.role_id = r.id) AS permission_count
             FROM roles r WHERE r.tenant_id = ? ORDER BY r.is_system DESC, r.name",
            [$tenantId]
        );
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM roles WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    public static function ownerRoleId(?int $tenantId = null): ?int
    {
        $tenantId ??= Tenant::id();
        $r = Database::fetchOne("SELECT id FROM roles WHERE tenant_id = ? AND name = 'Owner' AND is_system = 1", [$tenantId]);
        return $r ? (int)$r['id'] : null;
    }

    /** Permission keys granted to a role. */
    public static function permissionKeys(int $roleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return array_column(Database::fetchAll(
            "SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
             WHERE rp.role_id = ? AND rp.tenant_id = ?", [$roleId, $tenantId]
        ), 'key');
    }

    /** Create a custom (non-system) role. Returns the new id. */
    public static function create(string $name, string $description, array $keys, ?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        Database::query(
            'INSERT INTO roles (tenant_id, name, is_system, description) VALUES (?, ?, 0, ?)',
            [$tenantId, $name, $description]
        );
        $id = (int)Database::lastInsertId();
        self::setPermissions($id, $keys, $tenantId);
        AuditModel::log('role.create', 'role', $id, null, ['name' => $name, 'permissions' => array_values($keys)], $tenantId);
        return $id;
    }

    /** Update a custom role. System roles are immutable (returns false). */
    public static function update(int $id, string $name, string $description, array $keys, ?int $tenantId = null): bool
    {
        $tenantId ??= Tenant::id();
        $role = self::find($id, $tenantId);
        if (!$role || (int)$role['is_system'] === 1) return false;
        $beforeKeys = self::permissionKeys($id, $tenantId);
        Database::query('UPDATE roles SET name = ?, description = ? WHERE id = ? AND tenant_id = ?',
            [$name, $description, $id, $tenantId]);
        self::setPermissions($id, $keys, $tenantId);
        AuditModel::log('role.update', 'role', $id, ['name' => $role['name'], 'permissions' => $beforeKeys], ['name' => $name, 'permissions' => array_values($keys)], $tenantId);
        return true;
    }

    /** Delete a custom, unused role. Returns [ok, error]. */
    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $role = self::find($id, $tenantId);
        if (!$role) return [false, 'Role not found.'];
        if ((int)$role['is_system'] === 1) return [false, 'Built-in roles cannot be deleted.'];
        $inUse = (int)Database::fetchValue('SELECT COUNT(*) FROM users WHERE role_id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($inUse > 0) return [false, "This role is assigned to {$inUse} user(s). Reassign them first."];
        AuditModel::log('role.delete', 'role', $id, ['name' => $role['name']], null, $tenantId);
        Database::query('DELETE FROM role_permissions WHERE role_id = ? AND tenant_id = ?', [$id, $tenantId]);
        Database::query('DELETE FROM roles WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }

    /** Assignable roles for the Users UI (everything except Owner - Owner stays the founder). */
    public static function assignable(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll("SELECT id, name, description FROM roles WHERE tenant_id = ? AND name <> 'Owner' ORDER BY is_system DESC, name", [$tenantId]);
    }
}
