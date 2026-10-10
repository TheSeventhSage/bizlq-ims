<?php
class OpeningStockModel
{
    public static function getForDate(string $date, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        // Get all active products with their opening stock for this date (or last closing).
        // Correlated joins/subqueries scope to p.tenant_id so a product can only ever pick
        // up its own tenant's inventory/closing rows.
        return Database::fetchAll(
            "SELECT p.id AS product_id, p.name, p.unit,
                    COALESCE(i.quantity,0) AS current_quantity,
                    COALESCE(o.quantity_recorded, NULL) AS recorded_quantity,
                    COALESCE(
                      (SELECT cs.physical_quantity
                       FROM closing_stock_records cs
                       WHERE cs.product_id=p.id
                         AND cs.record_date < ?
                         AND cs.tenant_id = p.tenant_id
                       ORDER BY cs.record_date DESC LIMIT 1),
                      COALESCE(i.quantity,0)
                    ) AS suggested_quantity,
                    o.notes AS notes
             FROM products p
             LEFT JOIN inventory i ON i.product_id=p.id AND i.tenant_id=p.tenant_id
             LEFT JOIN opening_stock_records o ON o.product_id=p.id AND o.record_date=? AND o.tenant_id=p.tenant_id
             WHERE p.is_deleted=0 AND p.tenant_id=?
             ORDER BY p.name",
            [$date, $date, $tenantId]
        );
    }

    public static function saveBulk(string $date, array $entries): void
    {
        // entries: array of ['product_id'=>, 'quantity'=>, 'notes'=>,
        //                     'suggested_qty'=>, 'reason'=>, 'custom_note'=>]
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            foreach ($entries as $entry) {
                Database::query(
                    'INSERT INTO opening_stock_records (tenant_id, product_id, record_date, quantity_recorded, notes)
                     VALUES (?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE quantity_recorded=VALUES(quantity_recorded), notes=VALUES(notes)',
                    [$tenantId, $entry['product_id'], $date, $entry['quantity'], $entry['notes'] ?? null]
                );

                // Did the recorded opening qty differ from the pre-filled suggestion?
                $suggested = isset($entry['suggested_qty']) ? (float)$entry['suggested_qty'] : null;
                $changed   = $suggested !== null
                             && abs((float)$entry['quantity'] - $suggested) > 0.0001;

                if ($changed) {
                    $reason = trim((string)($entry['reason'] ?? ''));
                    $msg    = trim((string)($entry['custom_note'] ?? ''));
                    $note   = '[' . $reason . '] ' . $msg;
                } else {
                    $note = "Opening stock for {$date}";
                }

                // FR-RECON-01: on-hand becomes the counted opening quantity immediately,
                // recorded as a DELTA movement. No overwrite, no retro-editing of
                // yesterday's already-finalized close (INV-2 - history is not rewritten).
                InventoryModel::postCount(
                    (int)$entry['product_id'], (float)$entry['quantity'], 'opening_count', null, $note, $tenantId
                );
            }
            Database::commit();
        } catch (Exception $e) {
            Database::rollback();
            Logger::error('Opening stock save failed: ' . $e->getMessage());
            throw $e;
        }
    }
}

class ClosingStockModel
{
    public static function getForDate(string $date, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT p.id AS product_id, p.name, p.unit,
                    COALESCE(o.quantity_recorded, 0) AS opening_qty,
                    COALESCE(
                      (SELECT SUM(si.quantity)
                       FROM sale_items si
                       JOIN sales s ON s.id=si.sale_id
                       WHERE si.product_id=p.id AND s.sale_date=? AND s.status='completed' AND s.tenant_id=p.tenant_id),
                      0
                    ) AS sold_qty,
                    COALESCE(o.quantity_recorded,0) -
                    COALESCE(
                      (SELECT SUM(si.quantity)
                       FROM sale_items si
                       JOIN sales s ON s.id=si.sale_id
                       WHERE si.product_id=p.id AND s.sale_date=? AND s.status='completed' AND s.tenant_id=p.tenant_id),
                      0
                    ) +
                    COALESCE(
                      (SELECT SUM(sm.quantity)
                       FROM stock_movements sm
                       WHERE sm.product_id=p.id AND sm.tenant_id=p.tenant_id
                         AND sm.movement_type IN ('adjustment','cycle_count','purchase','return','reversal')
                         AND DATE(sm.created_at)=?
                         AND (o.created_at IS NULL OR sm.created_at >= o.created_at)),
                      0
                    ) AS expected_qty,
                    COALESCE(cs.physical_quantity, NULL) AS physical_quantity,
                    COALESCE(cs.variance, NULL) AS variance,
                    cs.notes AS notes,
                    cs.edit_reason AS edit_reason,
                    cs.edit_note AS edit_note
             FROM products p
             LEFT JOIN opening_stock_records o ON o.product_id=p.id AND o.record_date=? AND o.tenant_id=p.tenant_id
             LEFT JOIN closing_stock_records cs ON cs.product_id=p.id AND cs.record_date=? AND cs.tenant_id=p.tenant_id
             WHERE p.is_deleted=0 AND p.tenant_id=?
             ORDER BY p.name",
            [$date, $date, $date, $date, $date, $tenantId]
        );
    }

    public static function saveBulk(string $date, array $entries): void
    {
        $tenantId = Tenant::id();
        Database::beginTransaction();
        try {
            foreach ($entries as $entry) {
                $variance = $entry['physical_quantity'] - $entry['expected_quantity'];

                // Store the edit reason/note only when physical differs from expected.
                $differs    = abs((float)$entry['physical_quantity'] - (float)$entry['expected_quantity']) > 0.0001;
                $editReason = $differs ? (($entry['reason'] ?? '') !== '' ? $entry['reason'] : null) : null;
                $editNote   = $differs ? (($entry['custom_note'] ?? '') !== '' ? $entry['custom_note'] : null) : null;

                Database::query(
                    'INSERT INTO closing_stock_records
                     (tenant_id, product_id, record_date, physical_quantity, expected_quantity, variance, notes, edit_reason, edit_note)
                     VALUES (?,?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE
                       physical_quantity=VALUES(physical_quantity),
                       expected_quantity=VALUES(expected_quantity),
                       variance=VALUES(variance),
                       notes=VALUES(notes),
                       edit_reason=VALUES(edit_reason),
                       edit_note=VALUES(edit_note)',
                    [
                        $tenantId, $entry['product_id'], $date,
                        $entry['physical_quantity'], $entry['expected_quantity'],
                        $variance, $entry['notes'] ?? null,
                        $editReason, $editNote,
                    ]
                );
                // FR-RECON-08/FR-SYNC-01: the physical count is the source of truth, but
                // it is applied as a DELTA (physical − current), never a wholesale
                // overwrite. postCount row-locks the inventory row and logs the variance
                // as a 'closing_adjustment' movement, so on-hand always equals
                // SUM(movements). Runs in this transaction, so any failure rolls back.
                InventoryModel::postCount(
                    (int)$entry['product_id'], (float)$entry['physical_quantity'],
                    'closing_adjustment', null, "Closing count for {$date}", $tenantId
                );
            }
            Database::commit();
        } catch (Exception $e) {
            Database::rollback();
            Logger::error('Closing stock save failed: ' . $e->getMessage());
            throw $e;
        }
    }

    public static function reconciliationReport(string $date, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT p.name, p.unit,
                    COALESCE(o.quantity_recorded,0) AS opening_qty,
                    COALESCE(cs.physical_quantity,0) AS closing_qty,
                    COALESCE(cs.expected_quantity,0) AS expected_qty,
                    COALESCE(cs.variance,0) AS variance,
                    cs.notes
             FROM products p
             LEFT JOIN opening_stock_records o ON o.product_id=p.id AND o.record_date=? AND o.tenant_id=p.tenant_id
             LEFT JOIN closing_stock_records cs ON cs.product_id=p.id AND cs.record_date=? AND cs.tenant_id=p.tenant_id
             WHERE p.is_deleted=0 AND p.tenant_id=?
             ORDER BY p.name",
            [$date, $date, $tenantId]
        );
    }
}
