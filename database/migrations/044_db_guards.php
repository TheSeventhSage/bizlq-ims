<?php
// 044: rules the database enforces itself, not check-then-write code.
$one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
$has = fn(string $table, string $name) => $one("SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = '{$table}' AND constraint_name = '{$name}'") > 0;
$col = fn(string $table, string $c) => $one("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = '{$table}' AND column_name = '{$c}'") > 0;

$bad = $one('SELECT COUNT(*) FROM product_uoms WHERE factor < 2 OR factor <> FLOOR(factor)');
if ($bad > 0) throw new RuntimeException("044: {$bad} unit(s) are not whole factors of at least 2; fix them first (see migration 040)");
$pdo->exec('ALTER TABLE product_uoms MODIFY factor INT UNSIGNED NOT NULL');
if (!$has('product_uoms', 'chk_uom_factor')) $pdo->exec('ALTER TABLE product_uoms ADD CONSTRAINT chk_uom_factor CHECK (factor >= 2)');

// A business with two Main rows keeps the oldest as Main.
$pdo->exec('UPDATE locations l JOIN (SELECT tenant_id, MIN(id) AS keep FROM locations WHERE is_main = 1 GROUP BY tenant_id) m ON m.tenant_id = l.tenant_id SET l.is_main = 0 WHERE l.is_main = 1 AND l.id <> m.keep');
if (!$col('locations', 'main_guard')) $pdo->exec('ALTER TABLE locations ADD COLUMN main_guard TINYINT AS (IF(is_main = 1, 1, NULL)) STORED, ADD UNIQUE KEY uq_location_one_main (tenant_id, main_guard)');

$fks = [
    ['stock_transfers', 'fk_transfer_from', 'from_location_id', 'locations', 'SELECT COUNT(*) FROM stock_transfers t LEFT JOIN locations l ON l.id = t.from_location_id WHERE l.id IS NULL'],
    ['stock_transfers', 'fk_transfer_to', 'to_location_id', 'locations', 'SELECT COUNT(*) FROM stock_transfers t LEFT JOIN locations l ON l.id = t.to_location_id WHERE l.id IS NULL'],
    ['stock_by_location', 'fk_sbl_location', 'location_id', 'locations', 'SELECT COUNT(*) FROM stock_by_location s LEFT JOIN locations l ON l.id = s.location_id WHERE l.id IS NULL'],
    ['products', 'fk_products_tax_class', 'tax_class_id', 'tax_classes', 'SELECT COUNT(*) FROM products p LEFT JOIN tax_classes t ON t.id = p.tax_class_id WHERE p.tax_class_id IS NOT NULL AND t.id IS NULL'],
];
foreach ($fks as [$table, $name, $c, $ref, $orphans]) {
    if ($has($table, $name)) continue;
    $n = $one($orphans);
    if ($n > 0) { echo "  044: {$n} orphan row(s) in {$table}.{$c}; that key is skipped until the clean-up\n"; continue; }
    $pdo->exec("ALTER TABLE `{$table}` ADD CONSTRAINT `{$name}` FOREIGN KEY (`{$c}`) REFERENCES `{$ref}` (id)");
}
echo "  044: unit factor check, one Main per business and location and tax-class keys are in place\n";
