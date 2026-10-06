<?php
/**
 * TransferModel - move stock between locations (FR-LOC-03). Enterprise-tier.
 *
 * A transfer only rebalances per-location quantities; the product's total on-hand (inventory)
 * is unchanged. Under the derived-Main model (see LocationModel), only NON-main location rows
 * are written: moving to/from the Main Location adjusts the other side, and Main's derived
 * on-hand follows automatically. Transfers are immediate (source → destination in one step).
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
                'INSERT INTO stock_transfers (tenant_id, product_id, from_location_id, to_location_id, quantity, note, created_by)
                 VALUES (?,?,?,?,?,?,?)',
                [$tenantId, $productId, $fromLoc, $toLoc, $qty, $note ?: null, $_SESSION['user_id'] ?? null]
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
            return [true, ''];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Stock transfer failed: ' . $e->getMessage());
            return [false, 'The transfer could not be completed.'];
        }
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
