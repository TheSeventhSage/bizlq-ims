<?php
// 045: average cost column, intake movements, Enterprise keeps FIFO.
$has = (int)$pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'inventory' AND column_name = 'avg_cost'")->fetchColumn();
if (!$has) $pdo->exec('ALTER TABLE inventory ADD COLUMN avg_cost DECIMAL(18,4) NULL AFTER quantity');
$pdo->exec("ALTER TABLE stock_movements MODIFY movement_type ENUM('sale','adjustment','opening','closing','void','opening_count','closing_adjustment','cycle_count','reversal','purchase','return','transfer','intake') NOT NULL");
$n = $pdo->exec("INSERT IGNORE INTO tenant_settings (tenant_id, `key`, `value`, updated_by, updated_at)
                 SELECT id, 'stock.costing', '\"fifo\"', NULL, NOW() FROM tenants WHERE tier = 'enterprise'");
// FIFO businesses get a lot for any stock without one, at the product cost.
$fifo = "SELECT i.tenant_id, i.product_id, i.quantity - COALESCE((SELECT SUM(l.quantity_remaining) FROM cost_lots l WHERE l.product_id = i.product_id AND l.tenant_id = i.tenant_id), 0) AS gap, p.cost_price
         FROM inventory i JOIN products p ON p.id = i.product_id
         LEFT JOIN tenant_settings ts ON ts.tenant_id = i.tenant_id AND ts.`key` = 'stock.costing'
         JOIN tenants t ON t.id = i.tenant_id
         WHERE (ts.`value` = '\"fifo\"' OR (ts.`value` IS NULL AND t.tier = 'enterprise')) AND i.quantity > 0";
$add = $pdo->prepare('INSERT INTO cost_lots (tenant_id, product_id, grn_line_id, unit_cost, quantity_received, quantity_remaining) VALUES (?, ?, NULL, ?, ?, ?)');
$lots = 0;
foreach ($pdo->query($fifo)->fetchAll(PDO::FETCH_ASSOC) as $r) if ((float)$r['gap'] > 0.00005) { $add->execute([$r['tenant_id'], $r['product_id'], (int)$r['cost_price'], $r['gap'], $r['gap']]); $lots++; }
echo "  045: {$lots} lot(s) opened for FIFO stock that had none
";
echo "  045: average cost column and intake type added; {$n} Enterprise business(es) keep FIFO\n";
