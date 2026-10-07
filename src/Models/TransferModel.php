<?php
/**
 * TransferModel - move stock between locations (FR-LOC-03). Enterprise-tier.
 *
 * A transfer only rebalances per-location quantities; the product's total on-hand (inventory)
 * is unchanged. Under the derived-Main model (see LocationModel), only NON-main location rows
 * are written: moving to/from the Main Location adjusts the other side, and Main's derived
 * on-hand follows automatically.
 *
 * Two ways to move stock (FR-LOC-03):
 *   - dispatch() then receive() (or cancel()): stock leaves the source at dispatch and is IN TRANSIT,
 *     at no location, until it is received at the destination or sent back. Main's derived on-hand
 *     excludes stock in transit.
 *   - transfer(): both steps at once, for two places that are really one (same building, same day).
 * The product total never changes in either path.
 */
class TransferModel
{
    public static function all(int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $total = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_transfers WHERE tenant_id = ?', [$tenantId]);
        $pg    = paginate($total, $page);
        $rows  = Database::fetchAll(
            "SELECT t.*, p.name AS product_name, p.unit,
                    lf.name AS from_name, lt.name AS to_name
             FROM stock_transfers t
             JOIN products  p  ON p.id = t.product_id
             JOIN locations lf ON lf.id = t.from_location_id
             JOIN locations lt ON lt.id = t.to_location_id
             WHERE t.tenant_id = ?
             ORDER BY t.created_at DESC, t.id DESC
             LIMIT ? OFFSET ?",
            [$tenantId, $pg['perPage'], $pg['offset']]
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** Move $qty of a product from one location to another. Returns [ok, error]. */
    public static function transfer(int $productId, int $fromLoc, int $toLoc, float $qty, string $note = '', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $qty = round($qty, 2);
        if ($qty <= 0) return [false, 'Enter a quantity greater than zero.'];
        if ($fromLoc === $toLoc) return [false, 'Choose two different locations.'];

        $from = LocationModel::find($fromLoc, $tenantId);
        $to   = LocationModel::find($toLoc, $tenantId);
        if (!$from || !$to) return [false, 'Invalid location.'];
        if ((int)$to['is_active'] !== 1) return [false, 'The destination location is inactive.'];
        if (!ProductModel::find($productId, $tenantId)) return [false, 'Invalid product.'];
        if (!Permission::canUseLocation($fromLoc, $tenantId)) return [false, 'You can only send stock from your own locations.'];

        $available = LocationModel::productQtyAt($productId, $fromLoc, $tenantId);
        if ($qty - $available > 0.0000001) {
            return [false, "Only {$available} available at {$from['name']}."];
        }

        Database::beginTransaction();
        try {
            // Only non-main rows are written; Main is the derived remainder.
            if ((int)$from['is_main'] === 0) self::adjustNonMain($productId, $fromLoc, -$qty, $tenantId);
            if ((int)$to['is_main'] === 0)   self::adjustNonMain($productId, $toLoc,   $qty, $tenantId);

            Database::query(
                'INSERT INTO stock_transfers (tenant_id, product_id, from_location_id, to_location_id, quantity, status, received_at, received_by, note, created_by)
                 VALUES (?,?,?,?,?,"received",NOW(),?,?,?)',
                [$tenantId, $productId, $fromLoc, $toLoc, $qty, $_SESSION['user_id'] ?? null, $note ?: null, $_SESSION['user_id'] ?? null]
            );
            $transferId = (int)Database::lastInsertId();
            // A paired ledger entry (-qty out, +qty in). It nets to zero on the product total, so on-hand
            // still equals the sum of movements, while each location's own ledger stays provable.
            // Main is recorded as location NULL, like every other Main movement.
            foreach ([[$from, -$qty, "Transfer #{$transferId} to {$to['name']}"], [$to, $qty, "Transfer #{$transferId} from {$from['name']}"]] as [$l, $q, $n]) {
                Database::query(
                    'INSERT INTO stock_movements (tenant_id, product_id, location_id, movement_type, quantity, reference_id, notes)
                     VALUES (?,?,?,?,?,?,?)',
                    [$tenantId, $productId, (int)$l['is_main'] === 1 ? null : (int)$l['id'], 'transfer', $q, $transferId, $n]
                );
            }
            Database::commit();
            AuditModel::log('transfer.move', 'transfer', $transferId, null, ['product_id' => $productId, 'from' => $from['name'], 'to' => $to['name'], 'quantity' => $qty], $tenantId);
            return [true, ''];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Stock transfer failed: ' . $e->getMessage());
            return [false, 'The transfer could not be completed.'];
        }
    }

    /**
     * Dispatch stock: it leaves the source now and is in transit until received or cancelled.
     * Returns [ok, errorOrTransferId].
     */
    public static function dispatch(int $productId, int $fromLoc, int $toLoc, float $qty, string $note = '', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $qty = round($qty, 2);
        if ($qty <= 0) return [false, 'Enter a quantity greater than zero.'];
        if ($fromLoc === $toLoc) return [false, 'Choose two different locations.'];
        $from = LocationModel::find($fromLoc, $tenantId);
        $to   = LocationModel::find($toLoc, $tenantId);
        if (!$from || !$to) return [false, 'Invalid location.'];
        if ((int)$to['is_active'] !== 1) return [false, 'The destination location is inactive.'];
        if (!ProductModel::find($productId, $tenantId)) return [false, 'Invalid product.'];
        if (!Permission::canUseLocation($fromLoc, $tenantId)) return [false, 'You can only send stock from your own locations.'];

        Database::beginTransaction();
        try {
            InventoryModel::lockProduct($productId, $tenantId);   // serialise with sales of the same product
            $available = LocationModel::productQtyAt($productId, $fromLoc, $tenantId);
            if ($qty - $available > 0.0000001) {
                Database::rollback();
                return [false, "Only {$available} available at {$from['name']}."];
            }
            if ((int)$from['is_main'] === 0) self::adjustNonMain($productId, $fromLoc, -$qty, $tenantId);
            Database::query(
                'INSERT INTO stock_transfers (tenant_id, product_id, from_location_id, to_location_id, quantity, status, note, created_by)
                 VALUES (?,?,?,?,?,"in_transit",?,?)',
                [$tenantId, $productId, $fromLoc, $toLoc, $qty, $note ?: null, $_SESSION['user_id'] ?? null]
            );
            $id = (int)Database::lastInsertId();
            self::ledger($tenantId, $productId, $from, null, -$qty, $id, "Transfer #{$id} dispatched to {$to['name']}");
            self::ledger($tenantId, $productId, null, 0, $qty, $id, "Transfer #{$id} in transit from {$from['name']}");
            Database::commit();
            AuditModel::log('transfer.dispatch', 'transfer', $id, null, ['product_id' => $productId, 'from' => $from['name'], 'to' => $to['name'], 'quantity' => $qty], $tenantId);
            return [true, $id];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Stock dispatch failed: ' . $e->getMessage());
            return [false, 'The transfer could not be dispatched.'];
        }
    }

    /** Receive an in-transit transfer at its destination. Returns [ok, error]. */
    public static function receive(int $transferId, ?int $tenantId = null): array
    {
        return self::settle($transferId, true, $tenantId);
    }

    /** Cancel an in-transit transfer: the stock goes back to the source. Returns [ok, error]. */
    public static function cancel(int $transferId, ?int $tenantId = null): array
    {
        return self::settle($transferId, false, $tenantId);
    }

    private static function settle(int $transferId, bool $receive, ?int $tenantId): array
    {
        $tenantId ??= Tenant::id();
        Database::beginTransaction();
        try {
            $t = Database::fetchOne('SELECT * FROM stock_transfers WHERE id = ? AND tenant_id = ? FOR UPDATE', [$transferId, $tenantId]);
            if (!$t) { Database::rollback(); return [false, 'Transfer not found.']; }
            if ($t['status'] !== 'in_transit') { Database::rollback(); return [false, 'This transfer is already ' . $t['status'] . '.']; }
            $pid = (int)$t['product_id']; $qty = (float)$t['quantity'];
            InventoryModel::lockProduct($pid, $tenantId);
            $targetId = (int)($receive ? $t['to_location_id'] : $t['from_location_id']);
            if (!Permission::canUseLocation($targetId, $tenantId)) {
                Database::rollback();
                return [false, $receive ? 'Only someone at the destination can receive this.' : 'Only someone at the sending location can cancel this.'];
            }
            $target = LocationModel::find($targetId, $tenantId);
            if (!$target) { Database::rollback(); return [false, 'The location no longer exists.']; }
            if ((int)$target['is_main'] === 0) self::adjustNonMain($pid, $targetId, $qty, $tenantId);
            Database::query(
                "UPDATE stock_transfers SET status = ?, received_at = NOW(), received_by = ? WHERE id = ? AND tenant_id = ?",
                [$receive ? 'received' : 'cancelled', $_SESSION['user_id'] ?? null, $transferId, $tenantId]
            );
            $word = $receive ? 'received at' : 'returned to';
            self::ledger($tenantId, $pid, null, 0, -$qty, $transferId, "Transfer #{$transferId} {$word} {$target['name']}");
            self::ledger($tenantId, $pid, $target, null, $qty, $transferId, "Transfer #{$transferId} {$word} {$target['name']}");
            Database::commit();
            AuditModel::log($receive ? 'transfer.receive' : 'transfer.cancel', 'transfer', $transferId, ['status' => 'in_transit'], ['status' => $receive ? 'received' : 'cancelled', 'quantity' => $qty, 'location' => $target['name']], $tenantId);
            return [true, ''];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Transfer settle failed: ' . $e->getMessage());
            return [false, 'The transfer could not be updated.'];
        }
    }

    /**
     * A transfer ledger row. `$loc` is a location row (Main is stored as NULL), or null with `$raw`
     * set to store a literal location id (0 means "in transit").
     */
    private static function ledger(int $tenantId, int $productId, ?array $loc, ?int $raw, float $qty, int $transferId, string $note): void
    {
        $locationId = $loc !== null ? ((int)$loc['is_main'] === 1 ? null : (int)$loc['id']) : $raw;
        Database::query(
            'INSERT INTO stock_movements (tenant_id, product_id, location_id, movement_type, quantity, reference_id, notes)
             VALUES (?,?,?,?,?,?,?)',
            [$tenantId, $productId, $locationId, 'transfer', $qty, $transferId, $note]
        );
    }

    /** Transfers still on the road, for a badge. */
    public static function inTransitCount(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue("SELECT COUNT(*) FROM stock_transfers WHERE tenant_id = ? AND status = 'in_transit'", [$tenantId]);
    }

    /** Lock + upsert a non-main location's stock row by a signed delta (guards against negative). */
    private static function adjustNonMain(int $productId, int $locationId, float $delta, int $tenantId): void
    {
        $row = Database::fetchOne(
            'SELECT id, quantity FROM stock_by_location WHERE tenant_id = ? AND location_id = ? AND product_id = ? FOR UPDATE',
            [$tenantId, $locationId, $productId]
        );
        $current = $row ? (float)$row['quantity'] : 0.0;
        $new = round($current + $delta, 2);
        if ($new < -0.0000001) throw new RuntimeException('Insufficient stock at source location.');

        if ($row) {
            Database::query('UPDATE stock_by_location SET quantity = ? WHERE id = ?', [$new, $row['id']]);
        } else {
            Database::query('INSERT INTO stock_by_location (tenant_id, location_id, product_id, quantity) VALUES (?,?,?,?)',
                [$tenantId, $locationId, $productId, $new]);
        }
    }
}
