<?php
/**
 * SupplierModel - supplier master records (FR-PUR-01), tenant-scoped. Enterprise-tier only.
 */
class SupplierModel
{
    public static function all(?int $tenantId = null, bool $activeOnly = false): array
    {
        $tenantId ??= Tenant::id();
        $sql = "SELECT s.*,
                       (SELECT COUNT(*) FROM purchase_orders po WHERE po.supplier_id = s.id) AS po_count
                FROM suppliers s WHERE s.tenant_id = ?";
        if ($activeOnly) $sql .= ' AND s.is_active = 1';
        $sql .= ' ORDER BY s.name';
        return Database::fetchAll($sql, [$tenantId]);
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM suppliers WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    public static function create(array $d, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $name = trim($d['name'] ?? '');
        if ($name === '') return [false, 'Supplier name is required.'];
        if (Database::fetchOne('SELECT id FROM suppliers WHERE tenant_id = ? AND name = ?', [$tenantId, $name])) {
            return [false, 'A supplier with that name already exists.'];
        }
        Database::query(
            'INSERT INTO suppliers (tenant_id, name, contact_name, email, phone, terms) VALUES (?,?,?,?,?,?)',
            [$tenantId, $name, ($d['contact_name'] ?? '') ?: null, ($d['email'] ?? '') ?: null, ($d['phone'] ?? '') ?: null, ($d['terms'] ?? '') ?: null]
        );
        $newId = (int)Database::lastInsertId();
        AuditModel::log('supplier.create', 'supplier', $newId, null, AuditModel::snap($d, ['name','contact_name','email','phone','terms','is_active']), $tenantId);
        return [true, $newId];
    }

    public static function update(int $id, array $d, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $old = self::find($id, $tenantId);
        if (!$old) return [false, 'Supplier not found.'];
        $name = trim($d['name'] ?? '');
        if ($name === '') return [false, 'Supplier name is required.'];
        $clash = Database::fetchOne('SELECT id FROM suppliers WHERE tenant_id = ? AND name = ? AND id <> ?', [$tenantId, $name, $id]);
        if ($clash) return [false, 'Another supplier already uses that name.'];
        Database::query(
            'UPDATE suppliers SET name=?, contact_name=?, email=?, phone=?, terms=?, is_active=? WHERE id=? AND tenant_id=?',
            [$name, ($d['contact_name'] ?? '') ?: null, ($d['email'] ?? '') ?: null, ($d['phone'] ?? '') ?: null, ($d['terms'] ?? '') ?: null,
             !empty($d['is_active']) ? 1 : 0, $id, $tenantId]
        );
        AuditModel::log('supplier.update', 'supplier', $id, AuditModel::snap($old, ['name','contact_name','email','phone','terms','is_active']), AuditModel::snap($d + ['is_active' => !empty($d['is_active']) ? 1 : 0], ['name','contact_name','email','phone','terms','is_active']), $tenantId);
        return [true, ''];
    }

    /** Delete a supplier only if it has no purchase orders (protect history). */
    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $s = self::find($id, $tenantId);
        if (!$s) return [false, 'Supplier not found.'];
        if ((int)$s['is_system'] === 1) return [false, 'This system supplier cannot be deleted.'];
        $used = (int)Database::fetchValue('SELECT COUNT(*) FROM purchase_orders WHERE supplier_id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($used > 0) return [false, "This supplier has {$used} purchase order(s). Deactivate it instead."];
        AuditModel::log('supplier.delete', 'supplier', $id, AuditModel::snap($s, ['name', 'email', 'phone']), null, $tenantId);
        Database::query('DELETE FROM suppliers WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }
}
