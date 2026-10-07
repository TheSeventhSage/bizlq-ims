<?php
class ProductModel
{
    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['p.is_deleted = 0', 'p.tenant_id = ?'];
        $params = [$tenantId];

        if (!empty($filters['search'])) {
            $where[]  = 'p.name LIKE ?';
            $params[] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['category_id'])) {
            $where[]  = 'p.category_id = ?';
            $params[] = (int)$filters['category_id'];
        }

        $allowed = ['p.name','c.name','p.cost_price','p.selling_price','i.quantity','p.reorder_level'];
        $sort = in_array($filters['sort'] ?? '', $allowed) ? $filters['sort'] : 'p.name';
        $dir  = ($filters['dir'] ?? '') === 'desc' ? 'DESC' : 'ASC';

        $whereStr = implode(' AND ', $where);
        $total    = (int)Database::fetchValue(
            "SELECT COUNT(*) FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN inventory i ON i.product_id = p.id
             WHERE {$whereStr}",
            $params
        );
        $pg = paginate($total, $page);

        $rows = Database::fetchAll(
            "SELECT p.*, c.name AS category_name,
                    COALESCE(i.quantity, 0) AS quantity,
                    ROUND(COALESCE(i.quantity, 0) * p.cost_price) AS inventory_value,
                    CASE WHEN p.selling_price > 0 AND p.cost_price > 0
                         THEN ROUND(((p.selling_price - p.cost_price) / p.cost_price) * 100, 2)
                         ELSE 0 END AS margin_pct
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN inventory i ON i.product_id = p.id
             WHERE {$whereStr}
             ORDER BY {$sort} {$dir}
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** Unpaginated rows for CSV export (backlog B3), honouring the search + category filters. */
    public static function exportRows(array $filters = [], ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['p.is_deleted = 0', 'p.tenant_id = ?'];
        $params = [$tenantId];
        if (!empty($filters['search']))      { $where[] = 'p.name LIKE ?';     $params[] = '%' . $filters['search'] . '%'; }
        if (!empty($filters['category_id'])) { $where[] = 'p.category_id = ?';  $params[] = (int)$filters['category_id']; }
        $whereStr = implode(' AND ', $where);
        return Database::fetchAll(
            "SELECT p.name, c.name AS category_name, p.unit, p.cost_price, p.selling_price,
                    COALESCE(i.quantity,0) AS quantity, p.reorder_level,
                    CASE WHEN p.selling_price > 0 AND p.cost_price > 0
                         THEN ROUND(((p.selling_price - p.cost_price) / p.cost_price) * 100, 2) ELSE 0 END AS margin_pct
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN inventory i ON i.product_id = p.id
             WHERE {$whereStr}
             ORDER BY p.name",
            $params
        );
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            "SELECT p.*, c.name AS category_name, COALESCE(i.quantity,0) AS quantity
             FROM products p
             LEFT JOIN categories c ON c.id=p.category_id
             LEFT JOIN inventory i ON i.product_id=p.id
             WHERE p.id=? AND p.is_deleted=0 AND p.tenant_id=?",
            [$id, $tenantId]
        );
    }

    public static function create(array $data): int
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            Database::query(
                'INSERT INTO products (tenant_id,category_id,name,image_path,cost_price,selling_price,unit,reorder_level,description)
                 VALUES (?,?,?,?,?,?,?,?,?)',
                [
                    $tenantId, $data['category_id'], $data['name'], $data['image_path'] ?? null,
                    $data['cost_price'],  $data['selling_price'], $data['unit'],
                    $data['reorder_level'], $data['description'] ?? null,
                ]
            );
            $id = (int)Database::lastInsertId();

            // Initial stock through the append-only primitive: this creates the inventory
            // row (at 0) and, when initial_quantity > 0, logs the +delta as an 'adjustment'
            // movement - so on-hand == SUM(movements) holds from the product's first moment.
            InventoryModel::postCount(
                $id, (float)($data['initial_quantity'] ?? 0), 'adjustment', null,
                'Initial stock on product creation', $tenantId
            );

            Database::commit();
            AuditModel::log('product.create', 'product', $id, null, AuditModel::snap($data, ['name','category_id','cost_price','selling_price','unit','reorder_level']), $tenantId);
            return $id;
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Product create failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public static function update(int $id, array $data): void
    {
        $old = self::find($id);
        $set    = 'category_id=?,name=?,cost_price=?,selling_price=?,unit=?,reorder_level=?,description=?';
        $params = [
            $data['category_id'], $data['name'], $data['cost_price'],
            $data['selling_price'], $data['unit'], $data['reorder_level'],
            $data['description'] ?? null,
        ];
        if (isset($data['image_path'])) {
            $set      .= ',image_path=?';
            $params[]  = $data['image_path'];
        }
        $params[] = $id;
        $params[] = Tenant::id();
        Database::query("UPDATE products SET {$set} WHERE id=? AND tenant_id=?", $params);
        AuditModel::log('product.update', 'product', $id, AuditModel::snap($old, ['name','category_id','cost_price','selling_price','unit','reorder_level']), AuditModel::snap($data, ['name','category_id','cost_price','selling_price','unit','reorder_level']));
    }

    public static function softDelete(int $id): void
    {
        $old = self::find($id);
        if ($old) AuditModel::log('product.delete', 'product', $id, AuditModel::snap($old, ['name','category_id','cost_price','selling_price','unit','reorder_level']), null);
        Database::query('UPDATE products SET is_deleted=1 WHERE id=? AND tenant_id=?', [$id, Tenant::id()]);
    }

    public static function allActive(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT p.id, p.name, p.unit, p.cost_price, p.selling_price,
                    COALESCE(i.quantity,0) AS quantity, c.name AS category_name
             FROM products p
             LEFT JOIN categories c ON c.id=p.category_id
             LEFT JOIN inventory i ON i.product_id=p.id
             WHERE p.is_deleted=0 AND p.tenant_id=?
             ORDER BY p.name",
            [$tenantId]
        );
    }

    /** Upload image and return path relative to public dir, or null on failure. */
    public static function uploadImage(array $file): ?string
    {
        if ($file['error'] !== UPLOAD_ERR_OK) return null;
        if ($file['size'] > MAX_UPLOAD_SIZE) return null;

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        if (!in_array($mime, ALLOWED_IMAGE_TYPES)) return null;

        $ext      = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ALLOWED_IMAGE_EXTENSIONS)) return null;

        $filename = 'product_' . uniqid() . '.' . $ext;
        $dest     = UPLOAD_PATH . '/' . $filename;
        if (!move_uploaded_file($file['tmp_name'], $dest)) return null;

        return 'uploads/' . $filename;
    }
}
