<?php
/**
 * CycleCountModel - standard perpetual-inventory drift correction (FR-RECON-09).
 *
 * Instead of recounting the whole catalogue every day, an operator counts a subset of
 * products at any time; each counted item that differs from the on-hand ledger balance
 * posts a 'cycle_count' adjustment (a DELTA) through the append-only primitive. These
 * adjustments feed the closing "expected" calculation (FR-RECON-02), so a cycle count
 * never masquerades as a closing variance.
 */
class CycleCountModel
{
    /**
     * Active products with their current on-hand balance, for counting (tenant-scoped). With a
     * `$locationId` the balance shown is that location's own (Main's is the derived remainder).
     */
    public static function products(?int $tenantId = null, ?int $locationId = null): array
    {
        $tenantId ??= Tenant::id();
        $rows = self::productsTotal($tenantId);
        if ($locationId) {
            foreach ($rows as &$r) {
                $r['current_quantity'] = LocationModel::productQtyAt((int)$r['product_id'], $locationId, $tenantId);
            }
            unset($r);
        }
        return $rows;
    }

    private static function productsTotal(int $tenantId): array
    {
        return Database::fetchAll(
            "SELECT p.id AS product_id, p.name, p.unit,
                    COALESCE(i.quantity,0) AS current_quantity
             FROM products p
             LEFT JOIN inventory i ON i.product_id=p.id AND i.tenant_id=p.tenant_id
             WHERE p.is_deleted=0 AND p.tenant_id=?
             ORDER BY p.name",
            [$tenantId]
        );
    }

    /**
     * Record a cycle count. $counts: [ ['product_id'=>int,'counted'=>float,'note'=>string], ... ].
     * Only products actually supplied are touched; each posts a 'cycle_count' delta via
     * InventoryModel::postCount (which no-ops when the count equals the current balance).
     *
     * @return int number of products whose balance actually changed
     */
    public static function record(array $counts, ?int $tenantId = null, ?int $locationId = null): int
    {
        $tenantId ??= Tenant::id();
        $posted = 0;
        // A user restricted to certain locations counts only those, never the whole business.
        if (Permission::allowedLocationIds() !== null
            && ($locationId === null || !Permission::canUseLocation($locationId, $tenantId))) {
            throw new RuntimeException('You do not have access to count that location.');
        }
        Database::beginTransaction();
        try {
            foreach ($counts as $c) {
                $pid = (int)($c['product_id'] ?? 0);
                if ($pid <= 0) continue;
                $counted = (float)($c['counted'] ?? 0);
                $note    = trim((string)($c['note'] ?? '')) ?: 'Cycle count';
                $delta   = InventoryModel::postCount($pid, $counted, 'cycle_count', null, $note, $tenantId, $locationId);
                if (abs($delta) > 0.0000001) { $posted++; }
            }
            Database::commit();
            if ($posted > 0) AuditModel::log('stock.cycle_count', 'location', $locationId, null, ['products_adjusted' => $posted, 'counted' => count($counts)], $tenantId);
            return $posted;
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Cycle count failed: ' . $e->getMessage());
            throw $e;
        }
    }
}
