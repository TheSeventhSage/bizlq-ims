<?php
// 059: adjustments and counts record a reason and the cost moved.
$cols = array_column($pdo->query('SHOW COLUMNS FROM stock_movements')->fetchAll(PDO::FETCH_ASSOC), 'Field');
$add = [];
if (!in_array('reason', $cols, true)) $add[] = 'ADD COLUMN `reason` VARCHAR(16) NULL AFTER `notes`';
if (!in_array('value', $cols, true)) $add[] = 'ADD COLUMN `value` BIGINT NULL AFTER `reason`';
if ($add) $pdo->exec('ALTER TABLE stock_movements ' . implode(', ', $add));
echo '  059: ' . count($add) . " column(s) added to stock_movements\n";
