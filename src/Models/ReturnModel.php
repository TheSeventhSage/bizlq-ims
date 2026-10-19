<?php
/**
 * ReturnModel - customer returns & refunds (FR-RET). Enterprise-tier only.
 *
 * A return is NOT a void (FR-RET-01):
 *   • a void erases a same-day mistake - the sale never really happened;
 *   • a return is a real, later economic event - goods come back and money (or credit) goes out.
 *
 * FR-RET-04 is the subtle one: a return may reference a sale from an ALREADY-CLOSED day, but its
 * stock movement and its ledger entries are posted to the CURRENT day, carrying a reference to the
 * original sale. A closed day's reconciliation is therefore never rewritten - the correction lands
 * in today's numbers, which is exactly where the physical stock actually reappears. The current day
 * must be OPEN for the same reason every other stock-moving operation requires it (FR-RECON-03).
 */
class ReturnModel
{
    private const EPS = 0.005; // quantity tolerance (units, not money)

    /** How much of a sale line has already been returned. */
    public static function returnedQty(int $saleItemId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            'SELECT COALESCE(SUM(quantity),0) FROM return_lines WHERE sale_item_id = ? AND tenant_id = ?',
            [$saleItemId, $tenantId]
        );
    }

    /** The sale's lines annotated with how much of each is still returnable. */
    public static function returnableLines(int $saleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $lines = SaleModel::items($saleId, $tenantId);
        foreach ($lines as &$l) {
            $l['returned_qty']   = self::returnedQty((int)$l['id'], $tenantId);
            $l['returnable_qty'] = round((float)$l['quantity'] - $l['returned_qty'], 4);
            // Net unit price actually charged (i.e. after any discount on the original line), kobo.
            $l['net_unit_price'] = (float)$l['quantity'] > 0
                ? Money::perUnit((int)$l['line_revenue'], (float)$l['quantity'])
                : 0;
        }
        return $lines;
    }

    /**
     * Create a return against a sale.
     *   $lines = [['sale_item_id'=>int, 'quantity'=>float], ...]
     *   $refundMethod = 'cash' | 'credit_note'
     * Returns ['success'=>bool, 'return_id'=>int, 'credit_note_id'=>?int, 'error'=>string].
     */
    public static function create(int $saleId, array $lines, string $refundMethod = 'cash',
                                  string $reason = '', ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $today = \Ims\Modules\Day\Day::businessDate($tenantId, date('Y-m-d'));

        $sale = SaleModel::find($saleId, $tenantId);
        if (!$sale) return ['success' => false, 'error' => 'Sale not found.'];
        if ($sale['status'] !== 'completed') {
            return ['success' => false, 'error' => 'This sale was cancelled - there is nothing to return.'];
        }
        // A return posts stock TODAY, so it follows the same gate as a sale: daily mode needs an
        // open day; continuous mode is always allowed (FR-RECON-10). The ORIGINAL sale's day may be
        // long closed - that's fine and is the whole point of FR-RET-04.
        if (!ReconPolicy::salesAllowed($tenantId)) {
            return ['success' => false, 'error' => 'Open the business day before recording a return.'];
        }

        foreach ($lines as $l) {
            if (!empty($l['write_off']) && !empty($_SESSION['user_id']) && !Permission::can('returns.writeoff')) {
                return ['success' => false, 'error' => 'You may not write off returned goods.'];
            }
        }
        try {
            $r = \Ims\Modules\Returns\Returns::record($tenantId, $saleId, $lines, $refundMethod, $reason, $today, !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null);
        } catch (RuntimeException $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        } catch (Throwable $e) {
            Logger::error('Return failed: ' . $e->getMessage());
            return ['success' => false, 'error' => 'The return could not be recorded.'];
        }
        AuditModel::log('return.create', 'return', $r['return_id'], null, ['sale_id' => $saleId, 'refund_gross' => $r['refund_gross'], 'method' => $refundMethod, 'reason' => $reason], $tenantId);
        return ['success' => true, 'return_id' => $r['return_id'], 'credit_note_id' => $r['credit_note_id']];
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            'SELECT r.*, c.name AS customer_name FROM `returns` r
               LEFT JOIN customers c ON c.id = r.customer_id
              WHERE r.id = ? AND r.tenant_id = ?',
            [$id, $tenantId]
        );
    }

    public static function lines(int $returnId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT rl.*, p.name AS product_name, p.unit FROM return_lines rl
               JOIN products p ON p.id = rl.product_id
              WHERE rl.return_id = ? AND rl.tenant_id = ?',
            [$returnId, $tenantId]
        );
    }

    public static function all(int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $total = (int)Database::fetchValue('SELECT COUNT(*) FROM `returns` WHERE tenant_id = ?', [$tenantId]);
        $pg = paginate($total, $page);
        $rows = Database::fetchAll(
            'SELECT r.*, c.name AS customer_name FROM `returns` r
               LEFT JOIN customers c ON c.id = r.customer_id
              WHERE r.tenant_id = ?
              ORDER BY r.created_at DESC
              LIMIT ? OFFSET ?',
            [$tenantId, $pg['perPage'], $pg['offset']]
        );
        return ['data' => $rows, 'pagination' => $pg];
    }
}
