<?php
// 041: every stock quantity keeps four decimals (RV-03).
$cols = ['batches' => ['quantity_received', 'quantity_remaining'], 'closing_stock_records' => ['expected_quantity', 'physical_quantity', 'variance'],
         'cost_lots' => ['quantity_received', 'quantity_remaining'], 'grn_lines' => ['quantity'], 'inventory' => ['quantity'],
         'opening_stock_records' => ['quantity_recorded'], 'order_lines' => ['quantity'], 'po_lines' => ['quantity_ordered', 'quantity_received'],
         'return_lines' => ['quantity'], 'sale_batches' => ['quantity'], 'sale_cost_lots' => ['quantity'], 'sale_items' => ['quantity', 'uom_quantity'],
         'stock_by_location' => ['quantity'], 'stock_movements' => ['quantity', 'balance_after'], 'stock_transfers' => ['quantity']];
$info = $pdo->prepare('SELECT column_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
$n = 0;
foreach ($cols as $table => $list) {
    $mods = [];
    foreach ($list as $c) {
        $info->execute([$table, $c]);
        $col = $info->fetch(PDO::FETCH_ASSOC);
        if (!$col) throw new RuntimeException("041: {$table}.{$c} is missing");
        if ($col['column_type'] === 'decimal(14,4)') continue;
        $def = $col['column_default'];
        $mods[] = "MODIFY `{$c}` DECIMAL(14,4) " . ($col['is_nullable'] === 'YES' ? 'NULL' : 'NOT NULL')
            . ($def === null || strtoupper($def) === 'NULL' ? ($col['is_nullable'] === 'YES' ? ' DEFAULT NULL' : '') : ' DEFAULT ' . $pdo->quote(trim($def, "'")));
    }
    if ($mods) { $pdo->exec("ALTER TABLE `{$table}` " . implode(', ', $mods)); $n += count($mods); }
}
echo "  041: {$n} quantity column(s) now keep four decimals\n";
