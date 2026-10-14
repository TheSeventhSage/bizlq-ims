<?php
/**
 * BatchModel - batch/lot tracking with expiry (FR-BATCH-01/02). Enterprise-tier, opt-in per
 * product (`products.is_batch_tracked`).
 *
 * This is a parallel subledger that mirrors CostLotModel, but consumed **FEFO** (first-expiry-
 * first-out) rather than FIFO: the stock that expires soonest leaves first, which is what a real
 * stockroom does. Undated batches (no expiry) go last.
 *
 * Quantities here are BASE units, like everything else in the stock ledger. Consumption is
 * recorded in `sale_batches` so a void or return restores the exact batches.
 *
 * INVARIANT (tested): for a batch-tracked product, Σ(batches.quantity_remaining) == on-hand.
 * Stock that pre-dates batch tracking has no batch, so consumeFefo tolerates a shortfall rather
 * than blocking a sale - it never fabricates stock and never blocks the hot path.
 */
class BatchModel
{
    private const EPS = 0.0000001;

    /** Is this product batch-tracked? False whenever the feature is off (INV-1). */
    public static function isTracked(int $productId, ?int $tenantId = null): bool
    {
        if (class_exists('Tier') && !Tier::feature('batches')) return false;
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
            'SELECT COALESCE(is_batch_tracked,0) FROM products WHERE id = ? AND tenant_id = ?',
            [$productId, $tenantId]
        ) === 1;
    }

    /** Record a received batch (quantities in BASE units). */
    public static function addBatch(int $productId, string $code, ?string $expiry, float $qty,
                                    int $unitCost = 0, ?int $grnLineId = null, ?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        Database::query(
            'INSERT INTO batches (tenant_id, product_id, code, expiry_date, unit_cost, quantity_received, quantity_remaining, grn_line_id)
             VALUES (?,?,?,?,?,?,?,?)',
            [$tenantId, $productId, $code, $expiry ?: null, $unitCost, $qty, $qty, $grnLineId]
        );
        return (int)Database::lastInsertId();
    }

    /**
     * Consume $qty of a product FEFO. MUST run inside the caller's transaction - it row-locks the
     * batches (FOR UPDATE). Records allocations in `sale_batches`. Returns the quantity actually
     * drawn from batches; any shortfall (stock older than batch tracking) is simply not allocated,
     * so a sale is never blocked by missing batch history.
     */
    public static function consumeFefo(int $saleId, int $saleItemId, int $productId, float $qty, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        $remaining = $qty;
        $drawn     = 0.0;

        // FEFO: soonest expiry first; undated batches last; oldest id breaks ties.
        $batches = Database::fetchAll(
            'SELECT id, quantity_remaining FROM batches
              WHERE tenant_id = ? AND product_id = ? AND quantity_remaining > 0
              ORDER BY (expiry_date IS NULL), expiry_date ASC, id ASC
              FOR UPDATE',
            [$tenantId, $productId]
        );

        foreach ($batches as $b) {
            if ($remaining <= self::EPS) break;
            $take = min($remaining, (float)$b['quantity_remaining']);
            Database::query('UPDATE batches SET quantity_remaining = quantity_remaining - ? WHERE id = ?', [$take, $b['id']]);
            Database::query(
                'INSERT INTO sale_batches (tenant_id, sale_id, sale_item_id, batch_id, quantity) VALUES (?,?,?,?,?)',
                [$tenantId, $saleId, $saleItemId, $b['id'], $take]
            );
            $remaining -= $take;
            $drawn     += $take;
        }
        return round($drawn, 4);
    }

    /** Restore the batches a sale consumed (on void), then clear its allocations. */
    public static function restoreForSale(int $saleId, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        $allocs = Database::fetchAll(
            'SELECT batch_id, quantity FROM sale_batches WHERE sale_id = ? AND tenant_id = ?',
            [$saleId, $tenantId]
        );
        foreach ($allocs as $a) {
            Database::query(
                'UPDATE batches SET quantity_remaining = quantity_remaining + ? WHERE id = ? AND tenant_id = ?',
                [$a['quantity'], $a['batch_id'], $tenantId]
            );
        }
        Database::query('DELETE FROM sale_batches WHERE sale_id = ? AND tenant_id = ?', [$saleId, $tenantId]);
    }

    /**
     * Return $qty of a sale line's stock to the batches it came from (FR-RET-02), newest
     * allocation first. Must run inside the return's transaction. Returns the quantity restored;
     * any excess (line had no batch allocation) is left to the caller - the plain stock movement
     * has already put it back on hand.
     */
    public static function restoreForSaleItem(int $saleItemId, float $qty, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        $remaining = $qty;
        $restored  = 0.0;

        $allocs = Database::fetchAll(
            'SELECT id, batch_id, quantity FROM sale_batches WHERE sale_item_id = ? AND tenant_id = ? ORDER BY id DESC',
            [$saleItemId, $tenantId]
        );
        foreach ($allocs as $a) {
            if ($remaining <= self::EPS) break;
            $give = min($remaining, (float)$a['quantity']);
            Database::query('UPDATE batches SET quantity_remaining = quantity_remaining + ? WHERE id = ? AND tenant_id = ?',
                [$give, $a['batch_id'], $tenantId]);
            // Shrink (or drop) the allocation so the same stock can't be returned twice.
            $left = round((float)$a['quantity'] - $give, 4);
            if ($left > self::EPS) {
                Database::query('UPDATE sale_batches SET quantity = ? WHERE id = ?', [$left, $a['id']]);
            } else {
                Database::query('DELETE FROM sale_batches WHERE id = ?', [$a['id']]);
            }
            $remaining -= $give;
            $restored  += $give;
        }
        return round($restored, 4);
    }

    /** Batches for a product (optionally only those with stock left). */
    public static function forProduct(int $productId, bool $withStockOnly = false, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $sql = 'SELECT * FROM batches WHERE product_id = ? AND tenant_id = ?';
        if ($withStockOnly) $sql .= ' AND quantity_remaining > 0';
        $sql .= ' ORDER BY (expiry_date IS NULL), expiry_date ASC, id ASC';
        return Database::fetchAll($sql, [$productId, $tenantId]);
    }

    /** On-hand total held in batches for a product (should equal inventory for a tracked product). */
    public static function onHand(int $productId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            'SELECT COALESCE(SUM(quantity_remaining),0) FROM batches WHERE product_id = ? AND tenant_id = ?',
            [$productId, $tenantId]
        );
    }

    /**
     * Batches at or near expiry, with stock still on them (FR-BATCH-02). Drives the near-expiry
     * alert. $withinDays counts forward from today; already-expired batches are always included.
     */
    public static function expiring(int $withinDays = 30, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT b.*, p.name AS product_name, p.unit,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left
               FROM batches b
               JOIN products p ON p.id = b.product_id
              WHERE b.tenant_id = ?
                AND b.quantity_remaining > 0
                AND b.expiry_date IS NOT NULL
                AND b.expiry_date <= DATE_ADD(CURDATE(), INTERVAL ? DAY)
              ORDER BY b.expiry_date ASC",
            [$tenantId, $withinDays]
        );
    }

    /**
     * Receive stock for one product (backlog E: shared by the manual "opening batch" form
     * on batches.php and the mobile scan-intake session). A batch-tracked product requires a
     * batch code and is recorded via addBatch(); an untracked product just posts a plain
     * adjustment -- there is nowhere to store a batch/cost for it, same as before this existed.
     */
    public static function receiveStock(int $productId, float $qty, ?string $code = null, ?string $expiry = null,
                                        int $unitCost = 0, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        if (!ProductModel::find($productId, $tenantId)) return ['success' => false, 'error' => 'Product not found.'];
        if ($qty <= 0) return ['success' => false, 'error' => 'Quantity must be greater than 0.'];

        $tracked = self::isTracked($productId, $tenantId);
        $code    = trim((string)$code);
        if ($tracked && $code === '') {
            return ['success' => false, 'error' => 'A batch code is required for this product.'];
        }

        Database::beginTransaction();
        try {
            if ($tracked) {
                $batchId = self::addBatch($productId, $code, $expiry, $qty, $unitCost, null, $tenantId);
                $newQty  = InventoryModel::postMovement($productId, $qty, 'intake', $batchId, "Stock intake, batch {$code}", $tenantId, null, $unitCost > 0 ? $unitCost : null);
            } else {
                $newQty  = InventoryModel::postMovement($productId, $qty, 'intake', null, 'Stock intake', $tenantId, null, $unitCost > 0 ? $unitCost : null);
            }
            Database::commit();
            AuditModel::log('stock.intake', 'product', $productId, null, ['quantity' => $qty, 'batch' => $code ?: null, 'unit_cost' => $unitCost], $tenantId);
            return ['success' => true, 'new_quantity' => $newQty];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Stock intake failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'Could not record this intake.'];
        }
    }

    /** All batches for the listing page, newest first. */
    public static function all(int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $total = (int)Database::fetchValue('SELECT COUNT(*) FROM batches WHERE tenant_id = ?', [$tenantId]);
        $pg    = paginate($total, $page);
        $rows  = Database::fetchAll(
            "SELECT b.*, p.name AS product_name, p.unit,
                    DATEDIFF(b.expiry_date, CURDATE()) AS days_left
               FROM batches b JOIN products p ON p.id = b.product_id
              WHERE b.tenant_id = ?
              ORDER BY (b.expiry_date IS NULL), b.expiry_date ASC, b.id DESC
              LIMIT ? OFFSET ?",
            [$tenantId, $pg['perPage'], $pg['offset']]
        );
        return ['data' => $rows, 'pagination' => $pg];
    }
}
