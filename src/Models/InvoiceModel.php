<?php
/**
 * InvoiceModel - invoices/receivables and the customer-payment subledger (FR-CUST-03..04).
 * Enterprise-tier only.
 *
 * A credit sale creates exactly one invoice for the sale total (createForSale, called inside
 * the sale transaction). Payments reduce the outstanding balance and recompute status. This
 * model NEVER writes to financial_ledger: the revenue/COGS were already recognised when the
 * sale was recorded, so an AR receipt is not new revenue - keeping the P&L reconciliation
 * uncorrupted (INV-1).
 */
class InvoiceModel
{
    /** Create an invoice for a credit sale. MUST run inside the sale's transaction. */
    public static function createForSale(int $saleId, int $customerId, int $total,
                                         string $invoiceDate, ?string $dueDate, ?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        $n = (int)Database::fetchValue('SELECT COUNT(*) FROM invoices WHERE tenant_id = ?', [$tenantId]) + 1;
        $number = 'INV-' . str_pad((string)$n, 6, '0', STR_PAD_LEFT);
        $status = $total <= 0 ? 'paid' : 'unpaid';
        Database::query(
            'INSERT INTO invoices (tenant_id, customer_id, sale_id, invoice_number, invoice_date, due_date, total, amount_paid, status)
             VALUES (?,?,?,?,?,?,?,0,?)',
            [$tenantId, $customerId, $saleId, $number, $invoiceDate, $dueDate ?: null, $total, $status]
        );
        return (int)Database::lastInsertId();
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne(
            "SELECT i.*, c.name AS customer_name, c.email AS customer_email, c.phone AS customer_phone,
                    c.address AS customer_address
               FROM invoices i JOIN customers c ON c.id = i.customer_id
              WHERE i.id = ? AND i.tenant_id = ?",
            [$id, $tenantId]
        );
    }

    public static function all(array $filters = [], int $page = 1, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $where = ['i.tenant_id = ?']; $params = [$tenantId];
        if (!empty($filters['status'])) { $where[] = 'i.status = ?'; $params[] = $filters['status']; }
        if (!empty($filters['customer_id'])) { $where[] = 'i.customer_id = ?'; $params[] = (int)$filters['customer_id']; }
        if (!empty($filters['open'])) { $where[] = "i.status IN ('unpaid','partial')"; }
        $whereStr = 'WHERE ' . implode(' AND ', $where);
        $total = (int)Database::fetchValue("SELECT COUNT(*) FROM invoices i {$whereStr}", $params);
        $pg = paginate($total, $page);
        $rows = Database::fetchAll(
            "SELECT i.*, c.name AS customer_name,
                    (i.total - i.amount_paid) AS outstanding
               FROM invoices i JOIN customers c ON c.id = i.customer_id
               {$whereStr}
               ORDER BY i.created_at DESC
               LIMIT ? OFFSET ?",
            array_merge($params, [$pg['perPage'], $pg['offset']])
        );
        return ['data' => $rows, 'pagination' => $pg];
    }

    /** All invoices for one customer (newest first), no paging. */
    public static function forCustomer(int $customerId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            "SELECT i.*, (i.total - i.amount_paid) AS outstanding
               FROM invoices i
              WHERE i.customer_id = ? AND i.tenant_id = ?
              ORDER BY i.created_at DESC",
            [$customerId, $tenantId]
        );
    }

    public static function payments(int $invoiceId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT * FROM customer_payments WHERE invoice_id = ? AND tenant_id = ? ORDER BY created_at',
            [$invoiceId, $tenantId]
        );
    }

    /**
     * Apply a payment to one invoice. **The caller MUST already own a transaction** - this is the
     * shared core behind recordPayment(), recordCustomerPayment() and credit-note settlement
     * (CreditNoteModel), which each need to bundle several applies into one atomic unit. PDO has
     * no nested transactions, so the transaction boundary lives in the callers, not here.
     * Row-locks the invoice (FOR UPDATE) so concurrent payments can't over-apply. Throws on error.
     */
    public static function applyPaymentInTransaction(int $invoiceId, int $amount, string $method,
                                                     string $reference, string $note,
                                                     string $paidOn, int $tenantId): void
    {
        $method = in_array($method, ['cash', 'transfer', 'card', 'other', 'credit_note'], true) ? $method : 'cash';
        $userId = $_SESSION['user_id'] ?? null;

        $inv = Database::fetchOne('SELECT * FROM invoices WHERE id = ? AND tenant_id = ? FOR UPDATE', [$invoiceId, $tenantId]);
        if (!$inv) throw new RuntimeException('Invoice not found.');
        if ($inv['status'] === 'void') throw new RuntimeException('This invoice has been voided.');
        if ($inv['status'] === 'paid') throw new RuntimeException('This invoice is already fully paid.');

        $outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
        if ($amount > $outstanding) {
            throw new RuntimeException('Payment exceeds the outstanding balance of ' . Money::format($outstanding) . '.');
        }

        $newPaid = (int)$inv['amount_paid'] + $amount;
        $status  = $newPaid >= (int)$inv['total'] ? 'paid' : 'partial';
        Database::query('UPDATE invoices SET amount_paid = ?, status = ? WHERE id = ? AND tenant_id = ?',
            [$newPaid, $status, $invoiceId, $tenantId]);
        Database::query(
            'INSERT INTO customer_payments (tenant_id, customer_id, invoice_id, amount, method, reference, note, paid_on, created_by)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [$tenantId, (int)$inv['customer_id'], $invoiceId, $amount, $method,
             $reference ?: null, $note ?: null, $paidOn, $userId]
        );
    }

    /**
     * Record a payment against a single invoice (FR-CUST-04). Returns [ok, errorOrEmpty].
     */
    public static function recordPayment(int $invoiceId, int $amount, string $method = 'cash',
                                         string $reference = '', string $note = '',
                                         ?string $paidOn = null, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        if ($amount <= 0) return [false, 'Payment amount must be greater than zero.'];
        $paidOn = $paidOn ?: date('Y-m-d');

        Database::beginTransaction();
        try {
            self::applyPaymentInTransaction($invoiceId, $amount, $method, $reference, $note, $paidOn, $tenantId);
            Database::commit();
            AuditModel::log('payment.record', 'invoice', $invoiceId, null, ['amount' => $amount, 'method' => $method, 'reference' => $reference], $tenantId);
            return [true, ''];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Invoice payment failed: ' . $e->getMessage());
            return [false, $e->getMessage()];
        }
    }

    /**
     * Apply a lump payment across a customer's open invoices, oldest-due first (FR-CUST-04).
     * The whole allocation is one transaction - it applies in full or not at all.
     * Returns [ok, errorOrAllocatedCount].
     */
    public static function recordCustomerPayment(int $customerId, int $amount, string $method = 'cash',
                                                 string $reference = '', string $note = '',
                                                 ?string $paidOn = null, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        if ($amount <= 0) return [false, 'Payment amount must be greater than zero.'];
        $paidOn = $paidOn ?: date('Y-m-d');

        Database::beginTransaction();
        try {
            $applied = self::allocateInTransaction($customerId, $amount, $method, $reference, $note, $paidOn, $tenantId, true);
            Database::commit();
            AuditModel::log('payment.record', 'customer', $customerId, null, ['amount' => $amount, 'method' => $method, 'invoices_paid_into' => $applied], $tenantId);
            return [true, $applied];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Customer payment failed: ' . $e->getMessage());
            return [false, $e->getMessage()];
        }
    }

    /**
     * Spread an amount across a customer's open invoices, oldest-due first. **Caller owns the
     * transaction.** Returns the number of invoices touched, and (via $leftover) how much could
     * not be applied. When $mustApplyAll is true an unapplied remainder is an error (a cash
     * payment can't exceed what's owed); a credit note instead keeps the remainder as standing
     * credit, so it passes false.
     */
    public static function allocateInTransaction(int $customerId, int $amount, string $method,
                                                 string $reference, string $note, string $paidOn,
                                                 int $tenantId, bool $mustApplyAll, int &$leftover = 0): int
    {
        $open = Database::fetchAll(
            "SELECT id, (total - amount_paid) AS outstanding FROM invoices
              WHERE customer_id = ? AND tenant_id = ? AND status IN ('unpaid','partial')
              ORDER BY COALESCE(due_date, invoice_date), id",
            [$customerId, $tenantId]
        );
        if (!$open && $mustApplyAll) throw new RuntimeException('This customer has no open invoices.');

        $remaining = $amount;
        $applied   = 0;
        foreach ($open as $inv) {
            if ($remaining <= 0) break;
            $pay = min($remaining, (int)$inv['outstanding']);
            if ($pay <= 0) continue;
            self::applyPaymentInTransaction((int)$inv['id'], $pay, $method, $reference, $note, $paidOn, $tenantId);
            $remaining -= $pay;
            $applied++;
        }
        if ($mustApplyAll && $remaining > 0) {
            throw new RuntimeException('Payment of ' . Money::format($amount) .
                ' exceeds total outstanding by ' . Money::format($remaining) . '.');
        }
        $leftover = $remaining;
        return $applied;
    }

    /**
     * Void the invoice tied to a voided sale (same-day void path). Refuses if any payment
     * has already been applied - that must be unwound with a return/credit note (Phase 6),
     * not a silent void. Returns [ok, errorOrEmpty]. Must run inside the sale's transaction.
     */
    public static function voidForSale(int $saleId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $inv = Database::fetchOne('SELECT * FROM invoices WHERE sale_id = ? AND tenant_id = ?', [$saleId, $tenantId]);
        if (!$inv) return [true, '']; // cash sale - nothing to void
        if ($inv['status'] === 'void') return [true, ''];
        if ((int)$inv['amount_paid'] > 0) {
            return [false, 'This credit sale has recorded payments; issue a return/credit note instead of voiding.'];
        }
        Database::query("UPDATE invoices SET status = 'void' WHERE id = ? AND tenant_id = ?", [$inv['id'], $tenantId]);
        return [true, ''];
    }

    /** Total open receivables across all customers. */
    public static function totalOutstanding(?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
            "SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices
              WHERE tenant_id = ? AND status IN ('unpaid','partial')",
            [$tenantId]
        );
    }
}
