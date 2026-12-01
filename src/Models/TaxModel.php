<?php
/**
 * TaxModel - tax classes and rate resolution (FR-TAX-01/02). Enterprise-tier only.
 *
 * Resolution order for a product's rate (FR-TAX-02): the product's own tax class overrides the
 * one inherited from its category; if neither is set, there is NO tax - rate 0. That last case
 * is the SMB baseline (FR-TAX-06): with no tax class configured anywhere, every sale computes
 * gross = qty × price with zero tax, exactly as before this phase.
 */
class TaxModel
{
    public static function all(?int $tenantId = null, bool $activeOnly = false): array
    {
        $tenantId ??= Tenant::id();
        $sql = 'SELECT * FROM tax_classes WHERE tenant_id = ?';
        if ($activeOnly) $sql .= ' AND is_active = 1';
        $sql .= ' ORDER BY is_default DESC, name';
        return Database::fetchAll($sql, [$tenantId]);
    }

    public static function find(int $id, ?int $tenantId = null): ?array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchOne('SELECT * FROM tax_classes WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
    }

    public static function create(array $d, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $name = trim($d['name'] ?? '');
        if ($name === '') return [false, 'Tax class name is required.'];
        $rate = round((float)($d['rate'] ?? 0), 2);
        if ($rate < 0 || $rate > 100) return [false, 'Rate must be between 0 and 100.'];
        if (Database::fetchOne('SELECT id FROM tax_classes WHERE tenant_id = ? AND name = ?', [$tenantId, $name])) {
            return [false, 'A tax class with that name already exists.'];
        }
        $isDefault = !empty($d['is_default']) ? 1 : 0;
        Database::beginTransaction();
        try {
            if ($isDefault) Database::query('UPDATE tax_classes SET is_default = 0 WHERE tenant_id = ?', [$tenantId]);
            Database::query('INSERT INTO tax_classes (tenant_id, name, rate, is_default) VALUES (?,?,?,?)',
                [$tenantId, $name, $rate, $isDefault]);
            $id = (int)Database::lastInsertId();
            Database::commit();
            AuditModel::log('tax.create', 'tax_class', $id, null, ['name' => $name, 'rate' => $rate, 'is_default' => $isDefault], $tenantId);
            return [true, $id];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Tax class create failed: ' . $e->getMessage());
            return [false, $e->getMessage()];
        }
    }

    public static function update(int $id, array $d, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $old = self::find($id, $tenantId);
        if (!$old) return [false, 'Tax class not found.'];
        $name = trim($d['name'] ?? '');
        if ($name === '') return [false, 'Tax class name is required.'];
        $rate = round((float)($d['rate'] ?? 0), 2);
        if ($rate < 0 || $rate > 100) return [false, 'Rate must be between 0 and 100.'];
        if (Database::fetchOne('SELECT id FROM tax_classes WHERE tenant_id = ? AND name = ? AND id <> ?', [$tenantId, $name, $id])) {
            return [false, 'Another tax class already uses that name.'];
        }
        $isDefault = !empty($d['is_default']) ? 1 : 0;
        Database::beginTransaction();
        try {
            if ($isDefault) Database::query('UPDATE tax_classes SET is_default = 0 WHERE tenant_id = ?', [$tenantId]);
            Database::query('UPDATE tax_classes SET name=?, rate=?, is_default=?, is_active=? WHERE id=? AND tenant_id=?',
                [$name, $rate, $isDefault, !empty($d['is_active']) ? 1 : 0, $id, $tenantId]);
            Database::commit();
            AuditModel::log('tax.update', 'tax_class', $id, AuditModel::snap($old, ['name', 'rate', 'is_default', 'is_active']),
                ['name' => $name, 'rate' => $rate, 'is_default' => $isDefault, 'is_active' => !empty($d['is_active']) ? 1 : 0], $tenantId);
            return [true, ''];
        } catch (Throwable $e) {
            Database::rollback();
            Logger::error('Tax class update failed: ' . $e->getMessage());
            return [false, $e->getMessage()];
        }
    }

    /** Delete only if nothing references it (protect priced history). */
    public static function delete(int $id, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        $old = self::find($id, $tenantId);
        if (!$old) return [false, 'Tax class not found.'];
        $p = (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE tax_class_id = ? AND tenant_id = ?', [$id, $tenantId]);
        $c = (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE tax_class_id = ? AND tenant_id = ?', [$id, $tenantId]);
        if ($p + $c > 0) return [false, "This tax class is used by {$p} product(s) and {$c} category(ies). Deactivate it instead."];
        AuditModel::log('tax.delete', 'tax_class', $id, AuditModel::snap($old, ['name', 'rate']), null, $tenantId);
        Database::query('DELETE FROM tax_classes WHERE id = ? AND tenant_id = ?', [$id, $tenantId]);
        return [true, ''];
    }

    /**
     * The effective tax rate (%) for a product: product's class → category's class → 0.
     * Returns 0.0 when the tenant has no tax configured, or when tax isn't an enabled feature
     * (SMB) - which is what makes the sale path below byte-identical for SMB (FR-TAX-06).
     */
    public static function rateForProduct(int $productId, ?int $tenantId = null): float
    {
        $tenantId ??= Tenant::id();
        if (!class_exists('Tier') || !Tier::feature('tax')) return 0.0;
        $rate = Database::fetchValue(
            "SELECT COALESCE(pt.rate, ct.rate, 0)
               FROM products p
               LEFT JOIN tax_classes pt ON pt.id = p.tax_class_id AND pt.is_active = 1
               LEFT JOIN categories  c  ON c.id  = p.category_id
               LEFT JOIN tax_classes ct ON ct.id = c.tax_class_id AND ct.is_active = 1
              WHERE p.id = ? AND p.tenant_id = ?",
            [$productId, $tenantId]
        );
        return round((float)$rate, 2);
    }

    /**
     * Every category with its assigned tax class, for the assignment table (FR-TAX-02).
     * Unpaginated on purpose - the table assigns a class to each category in one pass, so it
     * must show them all (CategoryModel::all() is paginated and shaped for the catalogue page).
     */
    public static function categoriesWithClass(?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();
        return Database::fetchAll(
            'SELECT id, name, tax_class_id FROM categories WHERE tenant_id = ? ORDER BY name',
            [$tenantId]
        );
    }

    /** Assign a tax class to a category (products inherit unless overridden). */
    public static function setCategoryClass(int $categoryId, ?int $taxClassId, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        Database::query('UPDATE categories SET tax_class_id = ? WHERE id = ? AND tenant_id = ?',
            [$taxClassId ?: null, $categoryId, $tenantId]);
        AuditModel::log('tax.assign', 'category', $categoryId, null, ['tax_class_id' => $taxClassId ?: null], $tenantId);
    }

    /** Override a product's tax class (null = inherit from its category). */
    public static function setProductClass(int $productId, ?int $taxClassId, ?int $tenantId = null): void
    {
        $tenantId ??= Tenant::id();
        Database::query('UPDATE products SET tax_class_id = ? WHERE id = ? AND tenant_id = ?',
            [$taxClassId ?: null, $productId, $tenantId]);
        AuditModel::log('tax.assign', 'product', $productId, null, ['tax_class_id' => $taxClassId ?: null], $tenantId);
    }

    /**
     * VAT report over a date range (FR-TAX-05).
     *   output tax = tax charged on sales, LESS tax credited back on returns
     *   input  tax = tax paid on goods actually received in the period (GRN × the PO line's rate)
     *   net due   = output − input
     */
    public static function vatReport(string $from, string $to, ?int $tenantId = null): array
    {
        $tenantId ??= Tenant::id();

        // All figures are integer kobo. Per-line values are rounded once, in SQL, so the report
        // is the sum of real document amounts rather than one rounding of a long float total.
        $sum = fn(string $sql, array $p) => (int)Database::fetchValue($sql, $p);

        $salesNet = $sum(
            "SELECT COALESCE(SUM(s.revenue),0) FROM sales s
              WHERE s.tenant_id = ? AND s.status = 'completed' AND s.sale_date BETWEEN ? AND ?",
            [$tenantId, $from, $to]
        );
        $outputTax = $sum(
            "SELECT COALESCE(SUM(s.tax_total),0) FROM sales s
              WHERE s.tenant_id = ? AND s.status = 'completed' AND s.sale_date BETWEEN ? AND ?",
            [$tenantId, $from, $to]
        );
        $returnsNet = $sum(
            "SELECT COALESCE(SUM(r.refund_net),0) FROM `returns` r
              WHERE r.tenant_id = ? AND r.return_date BETWEEN ? AND ?",
            [$tenantId, $from, $to]
        );
        $returnsTax = $sum(
            "SELECT COALESCE(SUM(r.refund_tax),0) FROM `returns` r
              WHERE r.tenant_id = ? AND r.return_date BETWEEN ? AND ?",
            [$tenantId, $from, $to]
        );
        // Input tax: goods received in the period, taxed at the rate on their PO line.
        $purchaseNet = $sum(
            "SELECT COALESCE(SUM(ROUND(gl.quantity * gl.unit_cost)),0)
               FROM grn_lines gl
               JOIN goods_receipts g ON g.id = gl.grn_id
              WHERE g.tenant_id = ? AND g.created_at >= TIMESTAMP(?) AND g.created_at < DATE_ADD(?, INTERVAL 1 DAY)",
            [$tenantId, $from, $to]
        );
        $inputTax = $sum(
            "SELECT COALESCE(SUM(ROUND(ROUND(gl.quantity * gl.unit_cost) * pl.tax_rate / 100)),0)
               FROM grn_lines gl
               JOIN goods_receipts g ON g.id = gl.grn_id
               JOIN po_lines pl ON pl.id = gl.po_line_id
              WHERE g.tenant_id = ? AND g.created_at >= TIMESTAMP(?) AND g.created_at < DATE_ADD(?, INTERVAL 1 DAY)",
            [$tenantId, $from, $to]
        );

        // Input tax also includes VAT claimable on expenses.
        $expenseTax = $sum("SELECT COALESCE(SUM(input_tax),0) FROM expenses WHERE tenant_id = ? AND tax_recoverable = 1 AND expense_date BETWEEN ? AND ?", [$tenantId, $from, $to]);
        $goodsTax = $inputTax;
        $inputTax += $expenseTax;

        $netOutput = $outputTax - $returnsTax;
        return [
            'from' => $from, 'to' => $to,
            'sales_net'    => $salesNet,
            'output_tax'   => $outputTax,
            'returns_net'  => $returnsNet,
            'returns_tax'  => $returnsTax,
            'net_output_tax' => $netOutput,
            'purchases_net' => $purchaseNet,
            'input_tax'    => $inputTax,
            'net_payable'  => $netOutput - $inputTax,
            'parts'        => ['goods_tax' => $goodsTax, 'expense_tax' => $expenseTax],
        ];
    }
}
