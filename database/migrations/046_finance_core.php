<?php
// 046: document sequences, ledger locations and per-business receipt numbers.
$pdo->exec('CREATE TABLE IF NOT EXISTS document_sequences (
    tenant_id INT UNSIGNED NOT NULL, kind VARCHAR(16) NOT NULL, next BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (tenant_id, kind)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$col = fn(string $t, string $c) => (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{$t}' AND column_name = '{$c}'")->fetchColumn() > 0;
if (!$col('financial_ledger', 'location_id')) $pdo->exec('ALTER TABLE financial_ledger ADD COLUMN location_id INT UNSIGNED NULL AFTER tenant_id, ADD KEY idx_fl_location (tenant_id, location_id, ledger_date)');
$pdo->exec('UPDATE financial_ledger f LEFT JOIN sales s ON f.reference_type = \'sale\' AND s.id = f.reference_id
            JOIN locations m ON m.tenant_id = f.tenant_id AND m.is_main = 1
            SET f.location_id = COALESCE(s.location_id, m.id) WHERE f.location_id IS NULL');
if (!$col('sales', 'receipt_number')) $pdo->exec('ALTER TABLE sales ADD COLUMN receipt_number VARCHAR(20) NULL AFTER id, ADD UNIQUE KEY uq_sales_receipt (tenant_id, receipt_number)');
$pdo->exec("UPDATE sales s JOIN (SELECT id, ROW_NUMBER() OVER (PARTITION BY tenant_id ORDER BY id) AS n FROM sales) r ON r.id = s.id
            SET s.receipt_number = CONCAT('RCP-', LPAD(r.n, 6, '0')) WHERE s.receipt_number IS NULL");
$seed = $pdo->prepare('INSERT INTO document_sequences (tenant_id, kind, next) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE next = GREATEST(next, VALUES(next))');
foreach (['invoice' => ['invoices', 'invoice_number'], 'credit_note' => ['credit_notes', 'note_number'], 'receipt' => ['sales', 'receipt_number']] as $kind => [$t, $c]) {
    foreach ($pdo->query("SELECT tenant_id, MAX(CAST(SUBSTRING_INDEX({$c}, '-', -1) AS UNSIGNED)) FROM {$t} WHERE {$c} IS NOT NULL GROUP BY tenant_id")->fetchAll(PDO::FETCH_NUM) as [$tid, $max]) {
        $seed->execute([(int)$tid, $kind, (int)$max]);
    }
}
echo "  046: document sequences seeded; ledger rows carry a location; sales have receipt numbers\n";
