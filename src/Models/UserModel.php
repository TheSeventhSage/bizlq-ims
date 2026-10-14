<?php
/**
 * UserModel - tenant user management for RBAC (FR-RBAC-01/07).
 *
 * A tenant may have multiple users, each with a unique email/username platform-wide. The
 * founding Owner (the original tenant_admin) is protected: it can't be deleted, deactivated,
 * or stripped of ownership, and at least one Owner must always remain (FR-RBAC-07).
 */
class UserModel
{
    /** All users for the tenant with their role name and owner flag. */
    public static function all(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $ownerRoleId = RoleModel::ownerRoleId($tenantId);
        $rows = Database::fetchAll(
            "SELECT u.id, u.username, u.email, u.role, u.role_id, u.is_active, u.last_login_at,
                    r.name AS role_name
             FROM users u LEFT JOIN roles r ON r.id = u.role_id AND r.tenant_id = u.tenant_id
             WHERE u.tenant_id = ? ORDER BY u.created_at",
            [$tenantId]
        );
        foreach ($rows as &$r) {
            $r['is_owner'] = ($r['role'] === 'tenant_admin')
                || ($ownerRoleId !== null && (int)$r['role_id'] === $ownerRoleId);
            $r['role_label'] = $r['is_owner'] ? 'Owner' : ($r['role_name'] ?? 'No role');
        }
        return $rows;
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM users WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    /** Number of active owners (guards FR-RBAC-07). */
    public static function ownerCount(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        $ownerRoleId = RoleModel::ownerRoleId($tenantId);
        $sql = "SELECT COUNT(*) FROM users WHERE tenant_id = ? AND is_active = 1 AND (role = 'tenant_admin'";
        $params = [$tenantId];
        if ($ownerRoleId !== null) { $sql .= ' OR role_id = ?'; $params[] = $ownerRoleId; }
        $sql .= ')';
        return (int)Database::fetchValue($sql, $params);
    }

    public static function isOwnerRow(array $u, ?int $tenantId = null): bool
    {
        $ownerRoleId = RoleModel::ownerRoleId($tenantId);
        return ($u['role'] === 'tenant_admin') || ($ownerRoleId !== null && (int)$u['role_id'] === $ownerRoleId);
    }

    /**
     * Create a tenant user with a role. Email + username must be unique platform-wide
     * (enforced by DB unique keys - caller should surface a friendly message). Returns
     * [ok, error]. Owner-created users are active and pre-verified.
     */
    public static function create(string $username, string $email, string $password, int $roleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        if (strlen($password) < 8) return [false, 'Password must be at least 8 characters.'];
        if (str_contains($username, '@')) return [false, 'A username cannot contain an @ sign (people can sign in with their email address instead).'];
        $role = RoleModel::find($roleId, $tenantId);
        if (!$role) return [false, 'Invalid role.'];
        if ($role['name'] === 'Owner') return [false, 'The Owner role cannot be assigned to new users.'];

        // Pre-flight uniqueness (friendlier than a raw DB error).
        if (Database::fetchOne('SELECT id FROM users WHERE username = ?', [$username])) return [false, 'That username is already taken.'];
        if (Database::fetchOne('SELECT id FROM users WHERE email = ?', [$email]))       return [false, 'That email is already registered.'];

        try {
            Database::query(
                "INSERT INTO users (tenant_id, role, role_id, is_active, username, email, email_verified, password_hash)
                 VALUES (?, 'member', ?, 1, ?, ?, 1, ?)",
                [$tenantId, $roleId, $username, $email, password_hash($password, PASSWORD_BCRYPT)]
            );
            AuditModel::log('user.create', 'user', (int)Database::lastInsertId(),
                null, ['username' => $username, 'email' => $email, 'role_id' => $roleId], $tenantId);
            return [true, ''];
        } catch (Throwable $e) {
            Logger::error('User create failed: ' . $e->getMessage());
            return [false, 'Could not create the user.'];
        }
    }

    /** Change a user's role. The Owner cannot be reassigned; you cannot promote to Owner. */
    public static function setRole(int $id, int $roleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $user = self::find($id, $tenantId);
        if (!$user) return [false, 'User not found.'];
        if (self::isOwnerRow($user, $tenantId)) return [false, 'The Owner\'s role cannot be changed.'];
        $role = RoleModel::find($roleId, $tenantId);
        if (!$role || $role['name'] === 'Owner') return [false, 'Invalid role.'];
        Database::query('UPDATE users SET role_id = ? WHERE id = ? AND tenant_id = ?', [$roleId, $id, $tenantId]);
        AuditModel::log('user.role_change', 'user', $id,
            ['role_id' => $user['role_id']], ['role_id' => $roleId], $tenantId);
        return [true, ''];
    }

    /** Activate/deactivate a user. Cannot deactivate the last remaining owner. */
    public static function setActive(int $id, bool $active, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $user = self::find($id, $tenantId);
        if (!$user) return [false, 'User not found.'];
        // Owner rows are locked in id order before the count (F-061).
        $ok = Database::transaction(function () use ($id, $active, $user, $tenantId) {
            if (!$active && self::isOwnerRow($user, $tenantId)) {
                $ownerRoleId = RoleModel::ownerRoleId($tenantId);
                // Counted from the locked rows, never from a stale snapshot.
                $owners = Database::fetchAll("SELECT id, is_active FROM users WHERE tenant_id = ? AND (role = 'tenant_admin' OR role_id = ?) ORDER BY id FOR UPDATE", [$tenantId, $ownerRoleId ?? 0]);
                if (count(array_filter($owners, fn($o) => (int)$o['is_active'] === 1)) <= 1) return false;
            }
            Database::query('UPDATE users SET is_active = ? WHERE id = ? AND tenant_id = ?', [$active ? 1 : 0, $id, $tenantId]);
            return true;
        }, retry: true);
        if (!$ok) return [false, 'You cannot deactivate the last Owner.'];
        AuditModel::log($active ? 'user.activate' : 'user.deactivate', 'user', $id, null,
            ['username' => $user['username']], $tenantId);
        return [true, ''];
    }

    /** Set (or clear) this user's "don't show the sale summary confirmation again" preference. */
    public static function setHideSummaryModal(int $id, bool $hide, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        Database::query(
            'UPDATE users SET hide_sale_summary_modal = ? WHERE id = ? AND tenant_id = ?',
            [$hide ? 1 : 0, $id, $tenantId]
        );
    }

    /** Location ids a user is restricted to. An EMPTY array means unrestricted (all locations). */
    public static function locationIds(int $userId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return array_map('intval', array_column(
            Database::fetchAll('SELECT location_id FROM user_locations WHERE user_id = ? AND tenant_id = ?', [$userId, $tenantId]),
            'location_id'
        ));
    }

    /**
     * Replace a user's location assignment (FR-RBAC-06). An empty list lifts the restriction. An Owner
     * always works everywhere, so assigning one is refused. Returns [ok, error].
     */
    public static function setLocations(int $userId, array $locationIds, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $user = self::find($userId, $tenantId);
        if (!$user) return [false, 'User not found.'];
        if (self::isOwnerRow($user, $tenantId)) return [false, 'An Owner can use every location.'];
        $ids = array_values(array_unique(array_map('intval', $locationIds)));
        foreach ($ids as $lid) {
            if (!LocationModel::find($lid, $tenantId)) return [false, 'Unknown location.'];
        }
        $before = self::locationIds($userId, $tenantId);
        Database::beginTransaction();
        try {
            Database::query('DELETE FROM user_locations WHERE user_id = ? AND tenant_id = ?', [$userId, $tenantId]);
            foreach ($ids as $lid) {
                Database::query('INSERT INTO user_locations (tenant_id, user_id, location_id) VALUES (?,?,?)', [$tenantId, $userId, $lid]);
            }
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Set user locations failed: ' . $e->getMessage());
            return [false, 'Could not save the locations.'];
        }
        AuditModel::log('user.locations', 'user', $userId, ['locations' => $before], ['locations' => $ids], $tenantId);
        return [true, ''];
    }

    /** Delete a user. Owners are non-deletable (FR-RBAC-07). */
    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $user = self::find($id, $tenantId);
        if (!$user) return [false, 'User not found.'];
        if (self::isOwnerRow($user, $tenantId)) return [false, 'The Owner account cannot be deleted.'];
        if ((int)$id === (int)($_SESSION['user_id'] ?? 0)) return [false, 'You cannot delete your own account.'];
        Database::query('DELETE FROM user_locations WHERE user_id = ? AND tenant_id = ?', [$id, $tenantId]);
        Database::query('DELETE FROM users WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        AuditModel::log('user.delete', 'user', $id, ['username' => $user['username'], 'email' => $user['email']], null, $tenantId);
        return [true, ''];
    }
}
