<?php
// Read-only report: orphans, legacy rows and drift that block the schema work.
// Usage: php database/tools/data_health.php [--db=ims_db] ; it never writes.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require __DIR__ . '/../../config/config.php';
$opts = getopt('', ['db:']);
$dbName = $opts['db'] ?? DB_NAME;
if (!preg_match('/^[a-z0-9_]+$/', $dbName)) exit("Bad database name.\n");
$pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ";dbname={$dbName};charset=utf8mb4", DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET SESSION TRANSACTION READ ONLY');
$pdo->beginTransaction();

// [label, SQL returning offending rows (first column = business id when known)]
$checks = [
    'Orphans' => [
        'sale lines whose sale is missing'           => 'SELECT si.tenant_id, si.id FROM sale_items si LEFT JOIN sales s ON s.id = si.sale_id WHERE s.id IS NULL',
        'sales with no lines'                         => 'SELECT s.tenant_id, s.id FROM sales s LEFT JOIN sale_items si ON si.sale_id = s.id WHERE si.id IS NULL',
        'stock movements whose product is missing'    => 'SELECT m.tenant_id, m.id FROM stock_movements m LEFT JOIN products p ON p.id = m.product_id WHERE p.id IS NULL',
        'inventory rows whose product is missing'     => 'SELECT i.tenant_id, i.id FROM inventory i LEFT JOIN products p ON p.id = i.product_id WHERE p.id IS NULL',
        'products with no inventory row'              => 'SELECT p.tenant_id, p.id FROM products p LEFT JOIN inventory i ON i.product_id = p.id WHERE i.id IS NULL',
        'return lines whose sale line is missing'     => 'SELECT rl.tenant_id, rl.id FROM return_lines rl LEFT JOIN sale_items si ON si.id = rl.sale_item_id WHERE si.id IS NULL',
        'invoices whose sale is missing'              => 'SELECT v.tenant_id, v.id FROM invoices v LEFT JOIN sales s ON s.id = v.sale_id WHERE v.sale_id IS NOT NULL AND s.id IS NULL',
        'customer payments whose invoice is missing'  => 'SELECT cp.tenant_id, cp.id FROM customer_payments cp LEFT JOIN invoices v ON v.id = cp.invoice_id WHERE cp.invoice_id IS NOT NULL AND v.id IS NULL',
        "ledger rows for a missing sale"              => "SELECT f.tenant_id, f.id FROM financial_ledger f LEFT JOIN sales s ON s.id = f.reference_id WHERE f.reference_type = 'sale' AND s.id IS NULL",
        'cost lots whose product is missing'          => 'SELECT c.tenant_id, c.id FROM cost_lots c LEFT JOIN products p ON p.id = c.product_id WHERE p.id IS NULL',
        'order lines whose order is missing'          => "SELECT 'unknown', ol.id FROM order_lines ol LEFT JOIN orders o ON o.id = ol.order_id WHERE o.id IS NULL",
        'user locations pointing nowhere'             => 'SELECT ul.tenant_id, ul.user_id FROM user_locations ul LEFT JOIN users u ON u.id = ul.user_id LEFT JOIN locations l ON l.id = ul.location_id WHERE u.id IS NULL OR l.id IS NULL',
        'role permissions whose role is missing'      => 'SELECT rp.tenant_id, rp.role_id FROM role_permissions rp LEFT JOIN roles r ON r.id = rp.role_id WHERE r.id IS NULL',
        'rows of a business that no longer exists'    => '__GONE__',
    ],
    'Ledger' => [
        "legacy 'opening'/'closing' snapshot movements" => "SELECT tenant_id, id FROM stock_movements WHERE movement_type IN ('opening','closing')",
        'movements with a negative running balance'   => 'SELECT tenant_id, id FROM stock_movements WHERE balance_after < 0',
        'stock that differs from its ledger'          => 'SELECT i.tenant_id, i.product_id FROM inventory i LEFT JOIN (SELECT product_id, SUM(quantity) q FROM stock_movements GROUP BY product_id) m
                                                          ON m.product_id = i.product_id WHERE ABS(i.quantity - COALESCE(m.q, 0)) > 0.0001',
        'movements with no reference type'            => "SELECT tenant_id, id FROM stock_movements WHERE reference_type IS NULL AND reference_id IS NOT NULL",
        'ledger revenue not matching sale totals'     => "SELECT s.tenant_id, s.id FROM sales s LEFT JOIN (SELECT reference_id, SUM(amount) amt FROM financial_ledger
                                                          WHERE reference_type = 'sale' AND type = 'revenue' AND amount > 0 GROUP BY reference_id) f ON f.reference_id = s.id
                                                          WHERE s.status = 'completed' AND s.revenue <> COALESCE(f.amt, 0)",
    ],
    'Setup' => [
        'businesses with no Main location'            => 'SELECT t.id, t.business_name FROM tenants t LEFT JOIN locations l ON l.tenant_id = t.id AND l.is_main = 1 WHERE l.id IS NULL',
        'users still on the legacy role only'         => "SELECT tenant_id, id FROM users WHERE role_id IS NULL",
        'cash-ups with no location'                   => 'SELECT tenant_id, id FROM cash_ups WHERE location_id IS NULL',
        'units that are not a whole number of base units' => 'SELECT tenant_id, id FROM product_uoms WHERE factor < 2 OR factor <> FLOOR(factor)',
    ],
];

$tables = $pdo->query("SELECT table_name FROM information_schema.columns WHERE table_schema = " . $pdo->quote($dbName) . " AND column_name = 'tenant_id' AND table_name <> 'tenants'")->fetchAll(PDO::FETCH_COLUMN);
$checks['Orphans']['rows of a business that no longer exists'] = 'SELECT x.tenant_id, x.t FROM (' . implode(' UNION ALL ', array_map(fn($t) => "SELECT tenant_id, '{$t}' t FROM `{$t}`", $tables)) . ') x LEFT JOIN tenants b ON b.id = x.tenant_id WHERE x.tenant_id IS NOT NULL AND b.id IS NULL';

$issues = 0;
echo "Data health of {$dbName} (read-only)\n";
foreach ($checks as $group => $list) {
    echo "\n{$group}\n";
    foreach ($list as $label => $sql) {
        try { $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_NUM); }
        catch (PDOException $e) { printf("  %-48s ERROR %s\n", $label, $e->getMessage()); continue; }
        $n = count($rows);
        $by = [];
        foreach ($rows as $r) $by[$r[0] ?? '?'] = ($by[$r[0] ?? '?'] ?? 0) + 1;
        printf("  %-48s %s\n", $label, $n === 0 ? 'none' : $n . ' (by business: ' . implode(', ', array_map(fn($k, $v) => "#{$k}={$v}", array_keys($by), $by)) . ')');
        $issues += $n;
    }
}
$pdo->rollBack();
echo $issues ? "\n{$issues} row(s) need a decision before foreign keys can be added. Nothing was changed.\n" : "\nClean: nothing blocks the schema work.\n";
exit($issues ? 1 : 0);
