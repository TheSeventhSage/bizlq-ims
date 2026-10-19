<?php
// 049: tenders, VAT-inclusive prices, expense source, idempotent sales.
$col = fn(string $t, string $c) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{$t}' AND column_name = '{$c}'")->fetchColumn() > 0;
$pdo->exec("CREATE TABLE IF NOT EXISTS sale_payments (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, tenant_id INT UNSIGNED NOT NULL, sale_id INT UNSIGNED NOT NULL,
    method ENUM('cash','pos','transfer','ussd') NOT NULL, amount BIGINT NOT NULL, reference VARCHAR(80) NULL,
    KEY idx_sp_sale (tenant_id, sale_id), KEY idx_sp_method (tenant_id, method)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
if (!$col('tenants', 'vat_inclusive')) $pdo->exec('ALTER TABLE tenants ADD COLUMN vat_inclusive TINYINT(1) NOT NULL DEFAULT 0');
if (!$col('expenses', 'paid_from')) $pdo->exec("ALTER TABLE expenses ADD COLUMN paid_from ENUM('drawer','bank') NOT NULL DEFAULT 'bank', ADD COLUMN location_id INT UNSIGNED NULL");
if (!$col('sales', 'idem_key')) $pdo->exec('ALTER TABLE sales ADD COLUMN idem_key CHAR(64) NULL, ADD UNIQUE KEY uq_sales_idem (tenant_id, idem_key)');
$n = $pdo->exec("INSERT INTO sale_payments (tenant_id, sale_id, method, amount)
    SELECT s.tenant_id, s.id, 'cash', s.gross_total FROM sales s LEFT JOIN sale_payments p ON p.sale_id = s.id
    WHERE p.id IS NULL AND s.status = 'completed' AND COALESCE(s.payment_type, 'cash') = 'cash' AND s.gross_total > 0");
$pdo->exec("UPDATE sales SET payment_method = 'cash' WHERE payment_method IS NULL AND COALESCE(payment_type, 'cash') = 'cash'");
echo "  049: sale tenders, VAT-inclusive option, expense source and sale keys added; {$n} old cash sale(s) given a cash tender\n";
