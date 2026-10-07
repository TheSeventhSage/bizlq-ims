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
        'Manager'    => ['Day-to-day operations and approvals.', [
            'products.manage','inventory.manage','day.manage','sales.record','sales.void',
            'expenses.manage','financials.view','purchasing.manage','locations.manage','customers.manage',
            'cash.approve','audit.view','crm.view','crm.manage',
        ]],
        'Cashier'    => ['Records sales and daily opening/closing counts.', [
            'sales.record','day.manage','crm.view',
        ]],
        'Accountant' => ['Financials, expenses and invoicing (read-mostly).', [
            'financials.view','expenses.manage','customers.manage',
        ]],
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
            self::setPermissions($roleId, $keys === '*' ? $allKeys : $keys, $tenantId);
            $ids[$name] = $roleId;
        }
        return $ids;
    }

    /** Replace a role's permission grants with $keys. */
    public static function setPermissions(int $roleId, array $keys, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        Database::query('DELETE FROM role_permissions WHERE role_id = ? AND tenant_id = ?', [$roleId, $tenantId]);
        if (!$keys) return;
        $perms = Database::fetchAll('SELECT id, `key` FROM permissions');
        $byKey = array_column($perms, 'id', 'key');
        foreach (array_unique($keys) as $k) {
            if (isset($byKey[$k])) {
                Database::query(
                    'INSERT IGNORE INTO role_permissions (tenant_id, role_id, permission_id) VALUES (?, ?, ?)',
                    [$tenantId, $roleId, $byKey[$k]]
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
