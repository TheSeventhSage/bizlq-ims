<?php
class CategoryModel
{
    public static function all(string $sort = 'name', string $dir = 'asc', int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $allowed = ['name', 'description', 'product_count', 'created_at'];
        $sort = in_array($sort, $allowed) ? $sort : 'name';
        $dir  = $dir === 'desc' ? 'DESC' : 'ASC';

        $total = (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE tenant_id = ?', [$tenantId]);
        $pg    = paginate($total, $page);

        $rows = Database::fetchAll(
            "SELECT c.*, COUNT(p.id) AS product_count
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id AND p.is_deleted = 0 AND p.tenant_id = c.tenant_id
             WHERE c.tenant_id = ?
             GROUP BY c.id
             ORDER BY {$sort} {$dir}
             LIMIT ? OFFSET ?",
            [$tenantId, $pg['perPage'], $pg['offset']]
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    public static function allSimple(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll('SELECT id, name FROM categories WHERE tenant_id = ? ORDER BY name', [$tenantId]);
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM categories WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    public static function create(string $name, string $desc): int
    {
        Database::query(
            'INSERT INTO categories (tenant_id, name, description) VALUES (?, ?, ?)',
            [Tenant::id(), $name, $desc]
        );
        $id = (int)Database::lastInsertId();
        AuditModel::log('category.create', 'category', $id, null, ['name' => $name, 'description' => $desc]);
        return $id;
    }

    public static function update(int $id, string $name, string $desc): void
    {
        $old = self::find($id);
        AuditModel::log('category.update', 'category', $id, AuditModel::snap($old, ['name', 'description']), ['name' => $name, 'description' => $desc]);
        Database::query(
            'UPDATE categories SET name=?, description=? WHERE id=? AND tenant_id=?',
            [$name, $desc, $id, Tenant::id()]
        );
    }

    public static function delete(int $id): bool
    {
        $tenantId = Tenant::id();
        $count = (int)Database::fetchValue(
            'SELECT COUNT(*) FROM products WHERE category_id=? AND is_deleted=0 AND tenant_id=?',
            [$id, $tenantId]
        );
        if ($count > 0) return false;
        AuditModel::log('category.delete', 'category', $id, AuditModel::snap(self::find($id, $tenantId), ['name', 'description']), null, $tenantId);
        Database::query('DELETE FROM categories WHERE id=? AND tenant_id=?', [$id, $tenantId]);
        return true;
    }

    public static function nameExists(string $name, int $excludeId = 0): bool
    {
        return (bool)Database::fetchValue(
            'SELECT COUNT(*) FROM categories WHERE name=? AND id!=? AND tenant_id=?',
            [$name, $excludeId, Tenant::id()]
        );
    }
}
