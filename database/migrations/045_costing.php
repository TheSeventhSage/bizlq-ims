<?php
// 045: average cost column, intake movements, Enterprise keeps FIFO.
$has = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'inventory' AND column_name = 'avg_cost'")->fetchColumn();
if (!$has) $pdo->exec('ALTER TABLE inventory ADD COLUMN avg_cost DECIMAL(18,4) NULL AFTER quantity');
$pdo->exec("ALTER TABLE stock_movements MODIFY movement_type ENUM('sale','adjustment','opening','closing','void','opening_count','closing_adjustment','cycle_count','reversal','purchase','return','transfer','intake') NOT NULL");
$n = $pdo->exec("INSERT IGNORE INTO tenant_settings (tenant_id, `key`, `value`, updated_by, updated_at)
                 SELECT id, 'stock.costing', '\"fifo\"', NULL, NOW() FROM tenants WHERE tier = 'enterprise'");
echo "  045: average cost column and intake type added; {$n} Enterprise business(es) keep FIFO\n";
