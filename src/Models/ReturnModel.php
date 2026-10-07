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
            $l['returnable_qty'] = round((float)$l['quantity'] - $l['returned_qty'], 2);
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
        $today = date('Y-m-d');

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

        $refundMethod = $refundMethod === 'credit_note' ? 'credit_note' : 'cash';
        $customerId   = $sale['customer_id'] ? (int)$sale['customer_id'] : null;
        if ($refundMethod === 'credit_note' && !$customerId) {
            return ['success' => false, 'error' => 'A credit note needs a customer - this was an anonymous sale. Refund cash instead.'];
        }

        // Resolve and validate every requested line before touching anything.
        $prepared = [];
        foreach ($lines as $req) {
            $qty = round((float)($req['quantity'] ?? 0), 2);
            if ($qty <= 0) continue;
            $si = Database::fetchOne(
                'SELECT * FROM sale_items WHERE id = ? AND sale_id = ? AND tenant_id = ?',
                [(int)($req['sale_item_id'] ?? 0), $saleId, $tenantId]
            );
            if (!$si) return ['success' => false, 'error' => 'A line does not belong to this sale.'];

            $already    = self::returnedQty((int)$si['id'], $tenantId);
            $returnable = round((float)$si['quantity'] - $already, 2);
            if ($qty - $returnable > self::EPS) {
                return ['success' => false, 'error' => "Cannot return {$qty} - only {$returnable} of that line remains returnable."];
            }

            // Refund the NET price actually charged (pro-rata of any discount), plus its tax. Both the
            // refund and the cost restored are the returned share of the ORIGINAL line, so returning
            // the whole line reverses its revenue and cost to the kobo.
            $lineNet  = Money::ratio((int)$si['line_revenue'], $qty, (float)$si['quantity']);
            $taxRate  = (float)$si['tax_rate'];
            $lineTax  = Money::pct($lineNet, $taxRate);
            $unitCost = (int)$si['unit_cost'];     // post-FIFO actual cost of the original line
            $lineCogs = Money::ratio((int)$si['line_cogs'], $qty, (float)$si['quantity']);

            $prepared[] = [
                'sale_item_id' => (int)$si['id'],
                'product_id'   => (int)$si['product_id'],
                'quantity'     => $qty,
                'unit_price'   => (int)$si['unit_price'],
                'unit_cost'    => $unitCost,
                'line_net'     => $lineNet,
                'tax_rate'     => $taxRate,
                'tax_amount'   => $lineTax,
                'line_cogs'    => $lineCogs,
            ];
        }
        if (!$prepared) return ['success' => false, 'error' => 'Select at least one line (with a quantity) to return.'];

        $refundNet   = array_sum(array_column($prepared, 'line_net'));
        $refundTax   = array_sum(array_column($prepared, 'tax_amount'));
        $refundGross = $refundNet + $refundTax;
        $cogsBack    = array_sum(array_column($prepared, 'line_cogs'));

        $useFifo = class_exists('Tier') && Tier::feature('purchasing');

        Database::beginTransaction();
        try {
            Database::query(
                'INSERT INTO `returns` (tenant_id, sale_id, customer_id, return_date, refund_method,
                                        refund_net, refund_tax, refund_gross, cogs_restored, reason, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [$tenantId, $saleId, $customerId, $today, $refundMethod,
                 $refundNet, $refundTax, $refundGross, $cogsBack, $reason ?: null, $_SESSION['user_id'] ?? null]
            );
            $returnId = (int)Database::lastInsertId();

            foreach ($prepared as $p) {
                Database::query(
                    'INSERT INTO return_lines (tenant_id, return_id, sale_item_id, product_id, quantity,
                                               unit_price, unit_cost, line_net, tax_rate, tax_amount, line_cogs)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                    [$tenantId, $returnId, $p['sale_item_id'], $p['product_id'], $p['quantity'],
                     $p['unit_price'], $p['unit_cost'], $p['line_net'], $p['tax_rate'], $p['tax_amount'], $p['line_cogs']]
                );

                // FR-RET-02: restock via the append-only primitive, typed `return`, dated today.
                // Restocked where the goods were sold from (NULL = Main / no locations).
                InventoryModel::postMovement(
                    $p['product_id'], $p['quantity'], 'return', $returnId,
                    "Return #{$returnId} (Sale #{$saleId})", $tenantId,
                    $sale['location_id'] ? (int)$sale['location_id'] : null
                );

                // Returned goods re-enter inventory as a cost lot at the cost they left at, so
                // future FIFO consumption values them correctly. No-op for SMB.
                if ($useFifo) {
                    CostLotModel::addLot($p['product_id'], $p['unit_cost'], $p['quantity'], null, $tenantId);
                }

                // FR-BATCH-02: put the goods back into the very batches this line drew from, so a
                // batch-tracked product keeps Σ(batch remaining) == on-hand and the returned stock
                // carries its original expiry. Inert for untracked products and for SMB.
                if (class_exists('BatchModel') && BatchModel::isTracked($p['product_id'], $tenantId)) {
                    BatchModel::restoreForSaleItem($p['sale_item_id'], $p['quantity'], $tenantId);
                }
            }

            // FR-RET-02: reverse revenue and COGS with contra entries dated TODAY, referencing the
            // return. Never edits or deletes the original sale's rows - the ledger stays append-only
            // and the original (possibly closed) day's totals are untouched (FR-RET-04).
            Database::query(
                'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                 VALUES (?,"revenue",?,?,"return",?,?)',
                [$tenantId, -$refundNet, $returnId, $today, "Return #{$returnId} of Sale #{$saleId}"]
            );
            Database::query(
                'INSERT INTO financial_ledger (tenant_id, type, amount, reference_id, reference_type, ledger_date, description)
                 VALUES (?,"cogs",?,?,"return",?,?)',
                [$tenantId, -$cogsBack, $returnId, $today, "Return #{$returnId} of Sale #{$saleId}"]
            );

            // FR-RET-03: a credit note offsets the customer's balance (settled against their open
            // invoices oldest-first; any remainder stays as standing credit). A cash refund needs
            // no AR entry - money simply went back over the counter.
            $creditNoteId = null;
            if ($refundMethod === 'credit_note') {
                $creditNoteId = CreditNoteModel::issueInTransaction($customerId, $refundGross, $returnId, $today, $tenantId);
            }

            Database::commit();
            AuditModel::log('return.create', 'return', $returnId, null, ['sale_id' => $saleId, 'refund_gross' => $refundGross, 'method' => $refundMethod, 'reason' => $reason], $tenantId);
            return ['success' => true, 'return_id' => $returnId, 'credit_note_id' => $creditNoteId];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Return failed: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        }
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
