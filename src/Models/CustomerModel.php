<?php
/**
 * CustomerModel - customer master records (FR-CUST-01), tenant-scoped. Enterprise-tier only.
 *
 * A customer's balance is derived, never stored: Σ(total − amount_paid) over its open
 * invoices (FR-CUST-03). Aged receivables (FR-CUST-06) bucket that same outstanding amount
 * by how overdue each invoice is.
 */
class CustomerModel
{
    public static function all(?int $tenantId = null, bool $activeOnly = false): array
    {
        $tenantId ??= Tenant::id();
        $sql = "SELECT c.*,
                       (SELECT COALESCE(SUM(i.total - i.amount_paid),0)
                          FROM invoices i
                         WHERE i.customer_id = c.id
                           AND i.status IN ('unpaid','partial')) AS balance
                FROM customers c WHERE c.tenant_id = ?";
        if ($activeOnly) $sql .= ' AND c.is_active = 1';
        $sql .= ' ORDER BY c.name';
        return Database::fetchAll($sql, [$tenantId]);
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM customers WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    /** A customer's outstanding balance: Σ(total − amount_paid) over open invoices. */
    public static function balance(int $id, ?int $tenantId = null): int
    {
        $tenantId ??= Tenant::id();
        return (int)Database::fetchValue(
            "SELECT COALESCE(SUM(total - amount_paid),0) FROM invoices
             WHERE customer_id = ? AND tenant_id = ? AND status IN ('unpaid','partial')",
            [$id, $tenantId]
        );
    }

    /**
     * The other customer of this business who already has this phone number, or null. A number is the same number however it is
     * typed (0803 123 4567, +234 803 123 4567, 2348031234567), so it is compared in its normalised form; a value that is not a
     * valid mobile number is compared exactly as typed. An empty phone never clashes.
     */
    public static function phoneOwner(int $tenantId, string $phone, int $exceptId = 0): ?array
    {
        $phone = trim($phone);
        if ($phone === '') return null;
        $e164 = Phone::normalize($phone);
        return $e164 !== null
            ? Database::fetchOne('SELECT id, name FROM customers WHERE tenant_id = ? AND phone_e164 = ? AND id <> ? LIMIT 1', [$tenantId, $e164, $exceptId])
            : Database::fetchOne('SELECT id, name FROM customers WHERE tenant_id = ? AND phone = ? AND id <> ? LIMIT 1', [$tenantId, $phone, $exceptId]);
    }

    public static function create(array $d, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $name = trim($d['name'] ?? '');
        if ($name === '') return [false, 'Customer name is required.'];
        if (Database::fetchOne('SELECT id FROM customers WHERE tenant_id = ? AND name = ?', [$tenantId, $name])) {
            return [false, 'A customer with that name already exists.'];
        }
        if ($owner = self::phoneOwner($tenantId, (string)($d['phone'] ?? ''))) {
            return [false, 'That phone number already belongs to ' . $owner['name'] . '. Each customer needs their own number.'];
        }
        // phone_e164 is the normalised phone (the join key to the CRM); NULL when it is not a valid mobile number.
        // The insert and its feed pointer share one transaction (a pointer is written only while the integration is on).
        Database::beginTransaction();
        try {
            Database::query(
                'INSERT INTO customers (tenant_id, name, email, phone, phone_e164, address, credit_limit, notes)
                 VALUES (?,?,?,?,?,?,?,?)',
                [$tenantId, $name, ($d['email'] ?? '') ?: null, ($d['phone'] ?? '') ?: null, Phone::normalize((string)($d['phone'] ?? '')),
                 ($d['address'] ?? '') ?: null, (int)($d['credit_limit'] ?? 0), ($d['notes'] ?? '') ?: null]
            );
            $newId = (int)Database::lastInsertId();
            if (Phone::normalize((string)($d['phone'] ?? ''))) FeedModel::record($tenantId, 'customer', $newId);
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
        AuditModel::log('customer.create', 'customer', $newId, null, AuditModel::snap($d, ['name','email','phone','address','credit_limit','notes','is_active']), $tenantId);
        return [true, $newId];
    }

    public static function update(int $id, array $d, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $old = self::find($id, $tenantId);
        if (!$old) return [false, 'Customer not found.'];
        $name = trim($d['name'] ?? '');
        if ($name === '') return [false, 'Customer name is required.'];
        $clash = Database::fetchOne('SELECT id FROM customers WHERE tenant_id = ? AND name = ? AND id <> ?', [$tenantId, $name, $id]);
        if ($clash) return [false, 'Another customer already uses that name.'];
        if ($owner = self::phoneOwner($tenantId, (string)($d['phone'] ?? ''), $id)) {
            return [false, 'That phone number already belongs to ' . $owner['name'] . '. Each customer needs their own number.'];
        }
        Database::beginTransaction();
        try {
            Database::query(
                'UPDATE customers SET name=?, email=?, phone=?, phone_e164=?, address=?, credit_limit=?, notes=?, is_active=?
                 WHERE id=? AND tenant_id=?',
                [$name, ($d['email'] ?? '') ?: null, ($d['phone'] ?? '') ?: null, Phone::normalize((string)($d['phone'] ?? '')), ($d['address'] ?? '') ?: null,
                 (int)($d['credit_limit'] ?? 0), ($d['notes'] ?? '') ?: null,
                 !empty($d['is_active']) ? 1 : 0, $id, $tenantId]
            );
            if (Phone::normalize((string)($d['phone'] ?? ''))) FeedModel::record($tenantId, 'customer', $id);
            Database::commit();
        } catch (Throwable $e) {
            Database::rollback();
            throw $e;
        }
        AuditModel::log('customer.update', 'customer', $id, AuditModel::snap($old, ['name','email','phone','address','credit_limit','notes','is_active']), AuditModel::snap($d + ['is_active' => !empty($d['is_active']) ? 1 : 0], ['name','email','phone','address','credit_limit','notes','is_active']), $tenantId);
        return [true, ''];
    }

    /** Delete a customer only if it has no invoices (protect history). */
    // NDPA erasure: personal data goes, the money history stays, the Customers app is told.
    public static function erase(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $old = self::find($id, $tenantId);
        if (!$old) return [false, 'Customer not found.'];
        if (!empty($old['erased_at'])) return [false, 'This customer was already erased.'];
        Database::transaction(function () use ($id, $tenantId, $old) {
            Database::query("UPDATE customers SET name = 'Erased customer', email = NULL, phone = NULL, phone_e164 = NULL, address = NULL, notes = NULL, is_active = 0, erased_at = NOW() WHERE id = ? AND tenant_id = ?", [$id, $tenantId]);
            $sales = array_column(Database::fetchAll('SELECT id FROM sales WHERE customer_id = ? AND tenant_id = ?', [$id, $tenantId]), 'id');
            Database::query('UPDATE sales SET customer_phone = NULL, customer_name = NULL WHERE customer_id = ? AND tenant_id = ?', [$id, $tenantId]);
            FeedModel::record($tenantId, 'customer', $id);
            foreach ($sales as $sid) FeedModel::record($tenantId, 'sale', (int)$sid);
            AuditModel::log('customer.erase', 'customer', $id, ['name' => $old['name']], ['erased' => true], $tenantId);
        }, retry: true);
        return [true, ''];
    }

    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $old = self::find($id, $tenantId);
        if (!$old) return [false, 'Customer not found.'];
        $used = (int)Database::fetchValue('SELECT COUNT(*) FROM invoices WHERE customer_id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($used > 0) return [false, "This customer has {$used} invoice(s). Deactivate it instead."];
        AuditModel::log('customer.delete', 'customer', $id, AuditModel::snap($old, ['name', 'email', 'phone', 'credit_limit']), null, $tenantId);
        Database::query('DELETE FROM customers WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }

    /**
     * Aged-receivables report (FR-CUST-06). Every open invoice's outstanding amount is
     * bucketed by days past its due date (falling back to invoice_date when no due date):
     * current (not yet due), 1–30, 31–60, 61–90, 90+.
     */
    public static function agedReceivables(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $rows = Database::fetchAll(
            "SELECT i.customer_id, c.name AS customer_name,
                    i.total - i.amount_paid AS outstanding,
                    DATEDIFF(CURDATE(), COALESCE(i.due_date, i.invoice_date)) AS days_over
               FROM invoices i
               JOIN customers c ON c.id = i.customer_id
              WHERE i.tenant_id = ? AND i.status IN ('unpaid','partial')",
            [$tenantId]
        );

        $buckets = fn() => ['current' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'd90plus' => 0, 'total' => 0];
        $byCustomer = [];
        $totals = $buckets();

        foreach ($rows as $r) {
            $cid = (int)$r['customer_id'];
            $byCustomer[$cid] ??= ['name' => $r['customer_name']] + $buckets();
            $amt = (int)$r['outstanding'];
            $d   = (int)$r['days_over'];
            $b = $d <= 0 ? 'current' : ($d <= 30 ? 'd30' : ($d <= 60 ? 'd60' : ($d <= 90 ? 'd90' : 'd90plus')));
            $byCustomer[$cid][$b] += $amt;
            $byCustomer[$cid]['total'] += $amt;
            $totals[$b] += $amt;
            $totals['total'] += $amt;
        }
        return ['by_customer' => $byCustomer, 'totals' => $totals];
    }
}
