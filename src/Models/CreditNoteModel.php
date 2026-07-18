<?php
/**
 * CreditNoteModel — non-cash refunds that offset a customer's balance (FR-RET-03).
 * Enterprise-tier only.
 *
 * A credit note is issued for a returned amount and immediately settled against that customer's
 * open invoices, oldest-due first, through the existing AR subledger (customer_payments rows with
 * method 'credit_note'). Anything left over stays as *standing credit* on the note
 * (amount − applied_amount) and is applied automatically to their next invoice.
 *
 * Like the rest of the AR side, this never posts to financial_ledger — the revenue reversal for a
 * return is booked once by ReturnModel; settling AR is not a second economic event.
 */
class CreditNoteModel
{
    private const EPS = 0.005;

    /**
     * Issue a credit note and settle what it can against open invoices.
     * **The caller MUST already own a transaction** (ReturnModel::create does).
     * Returns the new credit-note id.
     */
    public static function issueInTransaction(int $customerId, float $amount, ?int $returnId,
                                              string $issuedOn, int $tenantId): int
    {
        $amount = round($amount, 2);
        if ($amount <= 0) throw new RuntimeException('Credit note amount must be greater than zero.');

        $n = (int)Database::fetchValue('SELECT COUNT(*) FROM credit_notes WHERE tenant_id = ?', [$tenantId]) + 1;
        $number = 'CN-' . str_pad((string)$n, 6, '0', STR_PAD_LEFT);

        Database::query(
            'INSERT INTO credit_notes (tenant_id, customer_id, return_id, note_number, amount, applied_amount, issued_on)
             VALUES (?,?,?,?,?,0,?)',
            [$tenantId, $customerId, $returnId, $number, $amount, $issuedOn]
        );
        $noteId = (int)Database::lastInsertId();

        // Settle against open invoices oldest-first. A remainder is fine — it stays as credit.
        $leftover = 0.0;
        InvoiceModel::allocateInTransaction(
            $customerId, $amount, 'credit_note', $number, 'Credit note ' . $number,
            $issuedOn, $tenantId, false, $leftover
        );
        $applied = round($amount - $leftover, 2);
        if ($applied > 0) {
            Database::query('UPDATE credit_notes SET applied_amount = ? WHERE id = ? AND tenant_id = ?',
                [$applied, $noteId, $tenantId]);
        }
        return $noteId;
    }

    /** Standing (unapplied) credit for a customer — money the business still owes them. */
    public static function unappliedCredit(int $customerId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        return (float)Database::fetchValue(
            'SELECT COALESCE(SUM(amount - applied_amount),0) FROM credit_notes WHERE customer_id = ? AND tenant_id = ?',
            [$customerId, $tenantId]
        );
    }

    public static function forCustomer(int $customerId, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT * FROM credit_notes WHERE customer_id = ? AND tenant_id = ? ORDER BY created_at DESC',
            [$customerId, $tenantId]
        );
    }

    public static function all(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT cn.*, c.name AS customer_name FROM credit_notes cn
               JOIN customers c ON c.id = cn.customer_id
              WHERE cn.tenant_id = ? ORDER BY cn.created_at DESC',
            [$tenantId]
        );
    }

    /**
     * Apply any standing credit a customer holds against their open invoices. Used after a new
     * invoice is raised so old credit doesn't sit idle. Caller owns the transaction.
     */
    public static function applyStandingCreditInTransaction(int $customerId, int $tenantId): void
    {
        $notes = Database::fetchAll(
            'SELECT * FROM credit_notes WHERE customer_id = ? AND tenant_id = ? AND (amount - applied_amount) > ?
             ORDER BY issued_on, id',
            [$customerId, $tenantId, self::EPS]
        );
        foreach ($notes as $note) {
            $avail = round((float)$note['amount'] - (float)$note['applied_amount'], 2);
            if ($avail <= self::EPS) continue;
            $leftover = 0.0;
            InvoiceModel::allocateInTransaction(
                $customerId, $avail, 'credit_note', $note['note_number'],
                'Credit note ' . $note['note_number'], date('Y-m-d'), $tenantId, false, $leftover
            );
            $applied = round($avail - $leftover, 2);
            if ($applied > 0) {
                Database::query('UPDATE credit_notes SET applied_amount = applied_amount + ? WHERE id = ? AND tenant_id = ?',
                    [$applied, $note['id'], $tenantId]);
            }
            if ($leftover > self::EPS) break; // nothing left to settle against
        }
    }
}
