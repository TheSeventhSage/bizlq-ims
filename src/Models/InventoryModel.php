<?php
class InventoryModel
{
    /**
     * Shared WHERE builder for the inventory list + export. Filters (all optional):
     *   search   -> product name contains
     *   category -> category id
     *   status   -> 'out' | 'low' | 'ok' (matches the stock_status CASE below)
     * Returns [whereSql, params]. With no filters it is byte-identical to the old query.
     */
    private static function filterWhere(array $filters, int $tenantId): array
    {
        $where  = ['p.is_deleted=0', 'p.tenant_id=?'];
        $params = [$tenantId];
        if (!empty($filters['search'])) {
            $where[]  = 'p.name LIKE ?';
            $params[] = '%' . $filters['search'] . '%';
        }
        if (!empty($filters['category'])) {
            $where[]  = 'p.category_id = ?';
            $params[] = (int)$filters['category'];
        }
        switch ($filters['status'] ?? '') {
            case 'out': $where[] = 'COALESCE(i.quantity,0) = 0'; break;
            case 'low': $where[] = 'COALESCE(i.quantity,0) > 0 AND COALESCE(i.quantity,0) <= p.reorder_level'; break;
            case 'ok':  $where[] = 'COALESCE(i.quantity,0) > p.reorder_level'; break;
        }
        return [implode(' AND ', $where), $params];
    }

    public static function all(int $page = 1, ?int $tenantId = null, array $filters = []): array
    {
        $tenantId ??= Tenant::id();
        [$whereSql, $params] = self::filterWhere($filters, $tenantId);

        $total = (int)Database::fetchValue(
            "SELECT COUNT(*) FROM products p
             LEFT JOIN inventory i ON i.product_id=p.id
             WHERE {$whereSql}",
            $params
        );
        $pg = paginate($total, $page);

        $rows = Database::fetchAll(
            "SELECT p.id AS product_id, p.name, p.unit, p.cost_price, p.selling_price,
                    p.reorder_level, c.name AS category_name,
                    COALESCE(i.quantity,0) AS quantity,
                    ROUND(COALESCE(i.quantity,0) * p.cost_price) AS inventory_value,
                    CASE
                      WHEN COALESCE(i.quantity,0) = 0 THEN 'Out of Stock'
                      WHEN COALESCE(i.quantity,0) <= p.reorder_level THEN 'Low'
                      ELSE 'OK'
                    END AS stock_status
             FROM products p
             LEFT JOIN categories c ON c.id=p.category_id
             LEFT JOIN inventory i ON i.product_id=p.id
             WHERE {$whereSql}
             ORDER BY p.name
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** Unpaginated rows for CSV export, honouring the same filters (backlog B3). */
    public static function exportRows(array $filters = [], ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        [$whereSql, $params] = self::filterWhere($filters, $tenantId);
        return Database::fetchAll(
            "SELECT p.name, p.unit, c.name AS category_name,
                    COALESCE(i.quantity,0) AS quantity, p.cost_price, p.selling_price,
                    ROUND(COALESCE(i.quantity,0) * p.cost_price) AS inventory_value, p.reorder_level,
                    CASE
                      WHEN COALESCE(i.quantity,0) = 0 THEN 'Out of Stock'
                      WHEN COALESCE(i.quantity,0) <= p.reorder_level THEN 'Low'
                      ELSE 'OK'
                    END AS stock_status
             FROM products p
             LEFT JOIN categories c ON c.id=p.category_id
             LEFT JOIN inventory i ON i.product_id=p.id
             WHERE {$whereSql}
             ORDER BY p.name",
            $params
        );
    }

    public static function totalValue(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
            "SELECT COALESCE(SUM(ROUND(i.quantity * p.cost_price)),0)
             FROM inventory i
             JOIN products p ON p.id=i.product_id
             WHERE p.is_deleted=0 AND p.tenant_id=?",
            [$tenantId]
        );
    }

    public static function totalProducts(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
            'SELECT COUNT(*) FROM products WHERE is_deleted=0 AND tenant_id=?',
            [$tenantId]
        );
    }

    public static function lowStockProducts(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT p.id, p.name, p.reorder_level, p.unit,
                    COALESCE(i.quantity,0) AS quantity
             FROM products p
             LEFT JOIN inventory i ON i.product_id=p.id
             WHERE p.is_deleted=0 AND p.tenant_id=?
               AND COALESCE(i.quantity,0) <= p.reorder_level
             ORDER BY quantity ASC",
            [$tenantId]
        );
    }

    public static function getQuantity(int $productId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            'SELECT COALESCE(quantity,0) FROM inventory WHERE product_id=? AND tenant_id=?',
            [$productId, $tenantId]
        );
    }

    // Delegates to the Stock module, the single writer.
    public static function postMovement(int $productId, float $delta, string $type,
                                        ?int $referenceId, string $notes, ?int $tenantId = null,
                                        ?int $locationId = null, ?int $unitCost = null, ?int $grnLineId = null): float
    {
        return \Ims\Modules\Stock\Stock::post($tenantId ?? Tenant::id(), $productId, $delta, $type, $referenceId, $notes, $locationId, $unitCost, $grnLineId);
    }

    public static function postCount(int $productId, float $target, string $type,
                                     ?int $referenceId, string $notes, ?int $tenantId = null,
                                     ?int $locationId = null, ?int $unitCost = null): float
    {
        return \Ims\Modules\Stock\Stock::count($tenantId ?? Tenant::id(), $productId, $target, $type, $referenceId, $notes, $locationId, $unitCost);
    }

    public static function lockProduct(int $productId, int $tenantId): float
    {
        return \Ims\Modules\Stock\Stock::lock($tenantId, [$productId])[$productId];
    }

    /**
     * Manual stock adjustment. Opens its own transaction and routes through the
     * append-only primitive. Returns false if it would drive on-hand negative.
     */
    public static function adjust(int $productId, float $delta, string $note, ?int $locationId = null): bool
    {
        $tenantId = Tenant::id();
        if (class_exists('Permission') && !Permission::canUseLocation($locationId, $tenantId)) return false;
        Database::beginTransaction();
        try {
            self::postMovement($productId, $delta, 'adjustment', null, $note, $tenantId, $locationId);
            Database::commit();
            AuditModel::log('stock.adjust', 'product', $productId, null, ['delta' => $delta, 'note' => $note, 'location_id' => $locationId], $tenantId);
            return true;
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Inventory adjust failed: ' . $e->getMessage());
            return false;
        }
    }

    public static function movements(int $productId, array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['sm.product_id = ?', 'sm.tenant_id = ?'];
        $params = [$productId, $tenantId];

        if (!empty($filters['type'])) {
            $where[]  = 'sm.movement_type = ?';
            $params[] = $filters['type'];
        }
        if (!empty($filters['from'])) {
            $where[]  = 'sm.created_at >= TIMESTAMP(?)';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'sm.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $filters['to'];
        }
        $whereStr = implode(' AND ', $where);
        $total    = (int)Database::fetchValue(
            "SELECT COUNT(*) FROM stock_movements sm WHERE {$whereStr}",
            $params
        );
        $pg = paginate($total, $page);

        $rows = Database::fetchAll(
            "SELECT sm.*, p.name AS product_name
             FROM stock_movements sm
             JOIN products p ON p.id=sm.product_id
             WHERE {$whereStr}
             ORDER BY sm.created_at DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** IN/OUT/net totals for a single product's movements over the filtered period. */
    public static function movementSummary(int $productId, array $filters = [], ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where  = ['sm.product_id = ?', 'sm.tenant_id = ?'];
        $params = [$productId, $tenantId];
        if (!empty($filters['type'])) { $where[] = 'sm.movement_type = ?'; $params[] = $filters['type']; }
        if (!empty($filters['from'])) { $where[] = 'sm.created_at >= TIMESTAMP(?)'; $params[] = $filters['from']; }
        if (!empty($filters['to']))   { $where[] = 'sm.created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $filters['to']; }
        $whereStr = implode(' AND ', $where);
        $row = Database::fetchOne(
            "SELECT COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END),0) AS total_in,
                    COALESCE(SUM(CASE WHEN quantity < 0 THEN quantity ELSE 0 END),0) AS total_out,
                    COALESCE(SUM(quantity),0) AS net
             FROM stock_movements sm WHERE {$whereStr}",
            $params
        );
        return $row ?? ['total_in' => 0, 'total_out' => 0, 'net' => 0];
    }


    /** Movement categories for the Stock Changes page: every movement type belongs to exactly one. */
    public const CATEGORIES = [
        'sales'       => ['label' => 'Sales',          'hint' => 'Stock sold, and put back when a sale is voided', 'types' => ['sale', 'void']],
        'received'    => ['label' => 'Stock received', 'hint' => 'Goods received from suppliers or taken in',      'types' => ['purchase', 'intake']],
        'returns'     => ['label' => 'Returns',        'hint' => 'Goods customers brought back',                   'types' => ['return']],
        'adjustments' => ['label' => 'Adjustments',    'hint' => 'Damage, loss, found stock, corrections',         'types' => ['adjustment', 'reversal']],
        'counts'      => ['label' => 'Counts',         'hint' => 'Opening, closing and cycle counts',              'types' => ['cycle_count', 'opening_count', 'closing_adjustment', 'opening', 'closing']],
        'transfers'   => ['label' => 'Transfers',      'hint' => 'Stock moved between locations',                  'types' => ['transfer']],
    ];

    private const TYPE_LABELS = [
        'sale' => 'Sale', 'void' => 'Sale voided', 'purchase' => 'Goods received', 'intake' => 'Stock intake', 'return' => 'Customer return',
        'adjustment' => 'Adjustment', 'reversal' => 'Reversal', 'cycle_count' => 'Cycle count', 'opening_count' => 'Opening count',
        'closing_adjustment' => 'Closing count', 'opening' => 'Opening (old)', 'closing' => 'Closing (old)', 'transfer' => 'Transfer',
    ];

    private const REFERENCE_TYPES = ['sale' => 'sale', 'void' => 'sale', 'purchase' => 'grn', 'return' => 'return', 'transfer' => 'transfer'];

    public static function categoryOf(string $type): string
    {
        foreach (self::CATEGORIES as $key => $c) if (in_array($type, $c['types'], true)) return $key;
        return 'adjustments';
    }

    public static function typeLabel(string $type): string
    {
        return self::TYPE_LABELS[$type] ?? ucfirst(str_replace('_', ' ', $type));
    }

    /** @return array{0:string,1:?string} label and link (null when there is no page for it) */
    public static function referenceOf(?string $refType, ?int $refId): array
    {
        if (!$refType || !$refId) return ['', null];
        return match ($refType) {
            'sale'     => ['Sale #' . $refId, 'sales.php?action=view&id=' . $refId],
            'grn'      => ['GRN #' . $refId, null],
            'return'   => ['Return #' . $refId, 'returns.php'],
            'transfer' => ['Transfer #' . $refId, 'transfers.php'],
            default    => [ucfirst($refType) . ' #' . $refId, null],
        };
    }

    /**
     * Totals per category for the same product and date filters: how many changes, stock in, stock out, net.
     * @return array<string,array{count:int,in:float,out:float,net:float}>
     */
    public static function categorySummary(int $tenantId, array $filters = []): array
    {
        $where = ['tenant_id = ?']; $params = [$tenantId];
        if (!empty($filters['product_id'])) { $where[] = 'product_id = ?'; $params[] = (int)$filters['product_id']; }
        if (!empty($filters['from']))       { $where[] = 'created_at >= TIMESTAMP(?)'; $params[] = $filters['from']; }
        if (!empty($filters['to']))         { $where[] = 'created_at < DATE_ADD(?, INTERVAL 1 DAY)'; $params[] = $filters['to']; }
        $byType = Database::fetchAll(
            'SELECT movement_type, COUNT(*) AS n, COALESCE(SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END),0) AS qin,
                    COALESCE(SUM(CASE WHEN quantity < 0 THEN -quantity ELSE 0 END),0) AS qout
               FROM stock_movements WHERE ' . implode(' AND ', $where) . ' GROUP BY movement_type', $params
        );
        $out = [];
        foreach (self::CATEGORIES as $k => $_) $out[$k] = ['count' => 0, 'in' => 0.0, 'out' => 0.0, 'net' => 0.0];
        foreach ($byType as $r) {
            $k = self::categoryOf($r['movement_type']);
            $out[$k]['count'] += (int)$r['n']; $out[$k]['in'] += (float)$r['qin']; $out[$k]['out'] += (float)$r['qout'];
        }
        foreach ($out as $k => $v) $out[$k]['net'] = $v['in'] - $v['out'];
        return $out;
    }

    /** Cross-product movement log (Stock Changes page). Paginates at 50 per page. */
    public static function allMovements(int $tenantId, array $filters = [], int $page = 1): array
    {
        $where  = ['sm.tenant_id = ?'];
        $params = [$tenantId];

        if (!empty($filters['product_id'])) {
            $where[]  = 'sm.product_id = ?';
            $params[] = (int)$filters['product_id'];
        }
        if (!empty($filters['type'])) {
            $where[]  = 'sm.movement_type = ?';
            $params[] = $filters['type'];
        }
        if (!empty($filters['category']) && isset(self::CATEGORIES[$filters['category']])) {
            $types    = self::CATEGORIES[$filters['category']]['types'];
            $where[]  = 'sm.movement_type IN (' . implode(',', array_fill(0, count($types), '?')) . ')';
            $params   = array_merge($params, $types);
        }
        if (!empty($filters['from'])) {
            $where[]  = 'sm.created_at >= TIMESTAMP(?)';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'sm.created_at < DATE_ADD(?, INTERVAL 1 DAY)';
            $params[] = $filters['to'];
        }

        $whereStr = implode(' AND ', $where);
        $total    = (int)Database::fetchValue(
            "SELECT COUNT(*) FROM stock_movements sm WHERE {$whereStr}",
            $params
        );
        $pg = paginate($total, $page, 50);

        $rows = Database::fetchAll(
            "SELECT sm.*, p.name AS product_name, p.unit, u.username AS done_by, l.name AS location_name
             FROM stock_movements sm
             JOIN products p ON p.id = sm.product_id
             LEFT JOIN users u ON u.id = sm.created_by AND u.tenant_id = sm.tenant_id
             LEFT JOIN locations l ON l.id = sm.location_id AND l.tenant_id = sm.tenant_id
             WHERE {$whereStr}
             ORDER BY sm.created_at DESC, sm.id DESC
             LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }
}
