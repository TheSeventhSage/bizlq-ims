<?php
// Gate: the Returns module (RV-14, RV-15, RV-16, F-050, F-051).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
Database::query("INSERT INTO tax_classes (tenant_id, name, rate, kind, is_active) VALUES (?, 'VAT', 7.5, 'standard', 1)", [$T]);
$vat = (int)Database::lastInsertId();
Database::query('INSERT INTO categories (tenant_id, name, tax_class_id) VALUES (?, ?, ?)', [$T, 'Ret cat', $vat]);
$cat = (int)Database::lastInsertId();
$mk = function (string $n, int $cost) use ($T, $cat) {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, ?, 1000, 'x')", [$T, $cat, $n, $cost]);
    $p = (int)Database::lastInsertId();
    Database::beginTransaction(); InventoryModel::postMovement($p, 10, 'purchase', null, 'stock', $T, null, $cost); Database::commit();
    return $p;
};
$onHand = fn(int $p) => (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]);
BusinessDayModel::openDay();

echo "\n=== R1: cumulative refunds (RV-16) ===\n";
$a = $mk('Thirds', 333);
$s = SaleModel::create(date('Y-m-d'), [['product_id' => $a, 'quantity' => 3, 'unit_price' => 1001]]);
$si = Database::fetchOne('SELECT id, line_revenue, tax_amount, line_cogs FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
for ($i = 0; $i < 3; $i++) ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 1]], 'cash', 'thirds', $T);
$sum = Database::fetchOne('SELECT SUM(line_net) n, SUM(tax_amount) t, SUM(line_cogs) c FROM return_lines WHERE sale_item_id = ?', [$si['id']]);
check('three thirds refund exactly the line, its tax and its cost', (int)$sum['n'] === (int)$si['line_revenue'] && (int)$sum['t'] === (int)$si['tax_amount'] && (int)$sum['c'] === (int)$si['line_cogs'], json_encode([$sum, $si]));
$r = ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 0.0001]], 'cash', 'more', $T);
check('nothing more can be returned once the line is back', !$r['success'] && str_contains($r['error'], 'remains returnable'));

echo "\n=== R2: write-off (RV-14) ===\n";
$b = $mk('Broken', 400);
$s = SaleModel::create(date('Y-m-d'), [['product_id' => $b, 'quantity' => 3, 'unit_price' => 1000]]);
$si = Database::fetchOne('SELECT id, line_revenue, line_cogs FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
$before = $onHand($b);
$r = ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 1, 'write_off' => true]], 'cash', 'broken', $T);
$ret = Database::fetchOne('SELECT refund_net, cogs_restored FROM `returns` WHERE id = ?', [$r['return_id']]);
check('a write-off refunds the money but puts nothing back on the shelf', $r['success'] && $onHand($b) === $before && (int)$ret['refund_net'] === 1000 && (int)$ret['cogs_restored'] === 0, json_encode($ret));
check('its cost stays booked (no cost reversal in the ledger)', (int)Database::fetchValue("SELECT amount FROM financial_ledger WHERE reference_type = 'return' AND reference_id = ? AND type = 'cogs'", [$r['return_id']]) === 0);
$r2 = ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 2]], 'cash', 'fine', $T);
$c2 = (int)Database::fetchValue('SELECT cogs_restored FROM `returns` WHERE id = ?', [$r2['return_id']]);
check('restocking the other two restores exactly their share of cost', $r2['success'] && $c2 === Bizlq\Core\Money::ratio((int)$si['line_cogs'], 2, 3) && $onHand($b) === $before + 2.0, "restored {$c2}");

echo "\n=== R3: the sale lock and void (F-050, F-051) ===\n";
$c = $mk('Void me', 100);
$s = SaleModel::create(date('Y-m-d'), [['product_id' => $c, 'quantity' => 5, 'unit_price' => 1000]]);
$si = Database::fetchOne('SELECT id FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 1]], 'cash', 'one', $T);
$v = SaleModel::void((int)$s['sale_id']);
check('a sale with a return cannot be voided', !$v['success'] && str_contains($v['error'], 'has a return') && Database::fetchValue('SELECT status FROM sales WHERE id = ?', [$s['sale_id']]) === 'completed');
$r = ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 3], ['sale_item_id' => $si['id'], 'quantity' => 2]], 'cash', 'twice in one', $T);
check('the same line twice in one return cannot exceed what is left', !$r['success']);
check('another business cannot return this sale', !ReturnModel::create((int)$s['sale_id'], [['sale_item_id' => $si['id'], 'quantity' => 1]], 'cash', 'x', roleBusiness('enterprise')[0])['success']);
$_SESSION['tenant_id'] = $T;

echo "\n=== R4: a small shop refunds on a later day (RV-15) ===\n";
[$S, $su] = roleBusiness('smb');
[$proc, $port] = startTestServer();
$js = login($port, $su['Owner']);
check('a small shop opens the refunds page', http($port, 'GET', '/returns.php', $js)['status'] === 200);
Database::query("INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, 'returns.later_day', 'false', NOW())", [$S]);
$off = http($port, 'GET', '/returns.php', $js);
check('...and not when the setting is off', $off['status'] === 302 && str_contains($off['location'], 'index.php'));
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
