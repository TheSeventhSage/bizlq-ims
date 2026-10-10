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

    /**
     * Canonical RELATIVE stock mutation (FR-RECON-05/08) - the only sanctioned way to
     * change on-hand by a delta (sales, voids, manual adjustments). Row-locks the
     * inventory row (SELECT … FOR UPDATE), applies the delta, and appends an immutable
     * stock_movements row recording that delta. MUST be called inside the caller's
     * open transaction so the row lock is held for the duration.
     *
     * Location (FR-LOC-04): `$locationId` says where the stock moved. null, or the Main Location, is
     * the derived remainder: only the product total changes, and a withdrawal may not push Main below
     * zero. A non-main location has its own stock_by_location row, locked and changed together with
     * the total, and may not go negative either. Either way the ledger row records the location
     * (NULL = Main), so "sum of locations == product total" holds by construction.
     *
     * @return float the new on-hand quantity (product total)
     * @throws RuntimeException if the movement would drive on-hand (or a location) below zero
     */
    public static function postMovement(int $productId, float $delta, string $type,
                                        ?int $referenceId, string $notes, ?int $tenantId = null,
                                        ?int $locationId = null): float
    {
        $tenantId ??= Tenant::id();
        $loc     = self::resolveLocation($locationId, $tenantId);
        $current = self::lockRow($productId, $tenantId);
        $new     = $current + $delta;
        if ($new < -0.0000001) {
            throw new RuntimeException('Insufficient stock: movement would drive quantity below zero.');
        }
        if ($loc['non_main_id'] !== null) {
            $at = self::lockLocationRow($productId, $loc['non_main_id'], $tenantId);
            if ($at + $delta < -0.0000001) {
                throw new RuntimeException('Insufficient stock at this location.');
            }
            Database::query(
                'UPDATE stock_by_location SET quantity=? WHERE tenant_id=? AND location_id=? AND product_id=?',
                [$at + $delta, $tenantId, $loc['non_main_id'], $productId]
            );
        } elseif ($delta < 0 && class_exists('Tier') && Tier::feature('locations')) {
            // Main is "everything not held elsewhere": a withdrawal at Main cannot exceed that.
            if ($new - LocationModel::heldElsewhere($productId, $tenantId) < -0.0000001) {
                throw new RuntimeException('Insufficient stock at the Main Location.');
            }
        }
        Database::query(
            'UPDATE inventory SET quantity=? WHERE product_id=? AND tenant_id=?',
            [$new, $productId, $tenantId]
        );
        self::record($tenantId, $productId, $loc['ledger_id'], $type, $delta, $referenceId, $notes);
        return $new;
    }

    /**
     * Canonical ABSOLUTE stock count (FR-RECON-01/09) for opening / closing / cycle
     * counts: sets on-hand to $target and records the CHANGE as a delta movement, so the
     * ledger stays append-only and on-hand always equals SUM(movements). Locks the row.
     * A zero delta logs no movement. MUST be called inside the caller's open transaction.
     *
     * With no `$locationId` the count is of the WHOLE product (the tenant-wide day opening/closing
     * and the classic cycle count): the product total becomes $target and any difference lands on
     * the Main Location, the derived remainder. With a location, the count is of THAT location:
     * its quantity becomes $target and the product total moves by the difference.
     *
     * @return float the delta applied (target - previous quantity counted)
     */
    public static function postCount(int $productId, float $target, string $type,
                                     ?int $referenceId, string $notes, ?int $tenantId = null,
                                     ?int $locationId = null): float
    {
        $tenantId ??= Tenant::id();
        $loc     = self::resolveLocation($locationId, $tenantId);
        $current = self::lockRow($productId, $tenantId);

        if ($locationId === null) {
            $delta = $target - $current;
        } elseif ($loc['non_main_id'] !== null) {
            $at    = self::lockLocationRow($productId, $loc['non_main_id'], $tenantId);
            $delta = $target - $at;
            Database::query(
                'UPDATE stock_by_location SET quantity=? WHERE tenant_id=? AND location_id=? AND product_id=?',
                [$target, $tenantId, $loc['non_main_id'], $productId]
            );
        } else {
            $delta = $target - ($current - LocationModel::heldElsewhere($productId, $tenantId));   // Main's derived on-hand
        }
        Database::query(
            'UPDATE inventory SET quantity=? WHERE product_id=? AND tenant_id=?',
            [$current + $delta, $productId, $tenantId]
        );
        if (abs($delta) > 0.0000001) {
            self::record($tenantId, $productId, $loc['ledger_id'], $type, $delta, $referenceId, $notes);
        }
        return $delta;
    }

    /**
     * Resolve an optional location id. Returns ['ledger_id' => value for stock_movements.location_id
     * (NULL for Main / no location), 'non_main_id' => the location whose stock row to change, or null].
     * A location that is not this tenant's is refused.
     */
    private static function resolveLocation(?int $locationId, int $tenantId): array
    {
        if (!$locationId) return ['ledger_id' => null, 'non_main_id' => null];
        $loc = Database::fetchOne('SELECT id, is_main FROM locations WHERE id=? AND tenant_id=?', [$locationId, $tenantId]);
        if (!$loc) throw new RuntimeException('Unknown stock location.');
        return (int)$loc['is_main'] === 1
            ? ['ledger_id' => null, 'non_main_id' => null]
            : ['ledger_id' => (int)$loc['id'], 'non_main_id' => (int)$loc['id']];
    }

    /** Lock a non-main location's stock row FOR UPDATE (creating it at 0 if missing); return its quantity. */
    private static function lockLocationRow(int $productId, int $locationId, int $tenantId): float
    {
        $row = Database::fetchOne(
            'SELECT quantity FROM stock_by_location WHERE tenant_id=? AND location_id=? AND product_id=? FOR UPDATE',
            [$tenantId, $locationId, $productId]
        );
        if ($row === null) {
            Database::query(
                'INSERT INTO stock_by_location (tenant_id, location_id, product_id, quantity) VALUES (?,?,?,0)',
                [$tenantId, $locationId, $productId]
            );
            return 0.0;
        }
        return (float)$row['quantity'];
    }

    /** Lock a product's inventory row for the rest of the caller's transaction (serialises it with sales). */
    public static function lockProduct(int $productId, int $tenantId): float
    {
        return self::lockRow($productId, $tenantId);
    }

    /** Lock the inventory row FOR UPDATE (creating it at 0 if missing); return current qty. */
    private static function lockRow(int $productId, int $tenantId): float
    {
        $row = Database::fetchOne(
            'SELECT quantity FROM inventory WHERE product_id=? AND tenant_id=? FOR UPDATE',
            [$productId, $tenantId]
        );
        if ($row === null) {
            Database::query(
                'INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,0)',
                [$tenantId, $productId]
            );
            return 0.0;
        }
        return (float)$row['quantity'];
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
            $where[]  = 'DATE(sm.created_at) >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'DATE(sm.created_at) <= ?';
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
        if (!empty($filters['from'])) { $where[] = 'DATE(sm.created_at) >= ?'; $params[] = $filters['from']; }
        if (!empty($filters['to']))   { $where[] = 'DATE(sm.created_at) <= ?'; $params[] = $filters['to']; }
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
        'received'    => ['label' => 'Stock received', 'hint' => 'Goods received from suppliers',                  'types' => ['purchase']],
        'returns'     => ['label' => 'Returns',        'hint' => 'Goods customers brought back',                   'types' => ['return']],
        'adjustments' => ['label' => 'Adjustments',    'hint' => 'Damage, loss, found stock, corrections',         'types' => ['adjustment', 'reversal']],
        'counts'      => ['label' => 'Counts',         'hint' => 'Opening, closing and cycle counts',              'types' => ['cycle_count', 'opening_count', 'closing_adjustment', 'opening', 'closing']],
        'transfers'   => ['label' => 'Transfers',      'hint' => 'Stock moved between locations',                  'types' => ['transfer']],
    ];

    private const TYPE_LABELS = [
        'sale' => 'Sale', 'void' => 'Sale voided', 'purchase' => 'Goods received', 'return' => 'Customer return',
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
     * The one place a ledger row is written. Records who did it and the product's on-hand total right after
     * (call it after the on-hand has been updated, inside the caller's transaction).
     */
    public static function record(int $tenantId, int $productId, ?int $locationId, string $type, float $qty, ?int $referenceId, string $notes): void
    {
        $after = Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ? AND tenant_id = ?', [$productId, $tenantId]);
        Database::query(
            'INSERT INTO stock_movements (tenant_id, product_id, location_id, movement_type, quantity, reference_id, notes, created_by, balance_after, reference_type)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$tenantId, $productId, $locationId, $type, $qty, $referenceId, $notes,
             !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
             $after !== false && $after !== null ? (float)$after : null,
             $referenceId ? (self::REFERENCE_TYPES[$type] ?? null) : null]
        );
    }

    /**
     * Totals per category for the same product and date filters: how many changes, stock in, stock out, net.
     * @return array<string,array{count:int,in:float,out:float,net:float}>
     */
    public static function categorySummary(int $tenantId, array $filters = []): array
    {
        $where = ['tenant_id = ?']; $params = [$tenantId];
        if (!empty($filters['product_id'])) { $where[] = 'product_id = ?'; $params[] = (int)$filters['product_id']; }
        if (!empty($filters['from']))       { $where[] = 'DATE(created_at) >= ?'; $params[] = $filters['from']; }
        if (!empty($filters['to']))         { $where[] = 'DATE(created_at) <= ?'; $params[] = $filters['to']; }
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
            $where[]  = 'DATE(sm.created_at) >= ?';
            $params[] = $filters['from'];
        }
        if (!empty($filters['to'])) {
            $where[]  = 'DATE(sm.created_at) <= ?';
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
