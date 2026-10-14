<?php
// Gate: costing methods (simple, FIFO, average), every stock-in costed, switch rules.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Stock\Costing;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function setMethod(int $t, string $m): void {
    Database::query("INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, 'stock.costing', ?, NOW()) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", [$t, json_encode($m)]);
}
function product(int $t, int $cat, string $name, int $cost): int {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, ?, 100000, 'pieces')", [$t, $cat, $name, $cost]);
    return (int)Database::lastInsertId();
}
function move(int $t, int $p, float $q, string $type, ?int $cost = null): void {
    Database::beginTransaction(); InventoryModel::postMovement($p, $q, $type, null, 'test', $t, null, $cost); Database::commit();
}
function sell(int $p, float $q): array {
    $r = SaleModel::create(date('Y-m-d'), [['product_id' => $p, 'quantity' => $q, 'unit_price' => 100000]]);
    return [$r, (int)Database::fetchValue('SELECT cogs FROM sales WHERE id = ?', [(int)($r['sale_id'] ?? 0)])];
}
$lots = fn(int $p) => (float)Database::fetchValue('SELECT COALESCE(SUM(quantity_remaining), 0) FROM cost_lots WHERE product_id = ?', [$p]);
$onHand = fn(int $p) => (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]);

[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Cost cat']);
$cat = (int)Database::lastInsertId();
BusinessDayModel::openDay();

echo "\n=== K1: simple ===\n";
setMethod($T, 'simple');
$s = product($T, $cat, 'Simple', 5000);
move($T, $s, 10, 'adjustment');
[$r, $cogs] = sell($s, 2);
check('a sale costs at the product cost price', $r['success'] && $cogs === 10000, "cogs {$cogs}");
check('simple opens no cost lots', $lots($s) === 0.0);

echo "\n=== K2: FIFO, every stock-in costed (F-055) ===\n";
setMethod($T, 'fifo');
$f = product($T, $cat, 'Fifo', 5000);
$res = BatchModel::receiveStock($f, 10, null, null, 3000, $T);
check('intake with a cost opens a lot at that cost', $res['success'] && (int)Database::fetchValue('SELECT unit_cost FROM cost_lots WHERE product_id = ? ORDER BY id LIMIT 1', [$f]) === 3000);
check('intake is its own movement type', Database::fetchValue('SELECT movement_type FROM stock_movements WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$f]) === 'intake');
move($T, $f, 5, 'adjustment');
check('a found-stock adjustment opens a lot at the product cost', (int)Database::fetchValue('SELECT unit_cost FROM cost_lots WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$f]) === 5000);
[$r, $cogs] = sell($f, 12);
check('a sale takes the oldest lots first (10 x 30 + 2 x 50)', $r['success'] && $cogs === 10 * 3000 + 2 * 5000, "cogs {$cogs}");
move($T, $f, -1, 'adjustment');
check('a loss consumes lots, so lots equal stock', abs($lots($f) - $onHand($f)) < 0.0001 && abs($onHand($f) - 2) < 0.0001, 'lots ' . $lots($f) . ' stock ' . $onHand($f));
Database::beginTransaction(); InventoryModel::postCount($f, 6, 'cycle_count', null, 'count', $T); Database::commit();
check('a count gain opens a lot; lots still equal stock', abs($lots($f) - 6) < 0.0001);
$sid = (int)$r['sale_id'];
$line = Database::fetchOne('SELECT id, unit_cost FROM sale_items WHERE sale_id = ?', [$sid]);
$ret = ReturnModel::create($sid, [['sale_item_id' => (int)$line['id'], 'quantity' => 1, 'restock' => 1]], 'cash', 'costing test', $T);
check('a restocked return comes back at the cost it left at', ($ret['success'] ?? false) && (int)Database::fetchValue('SELECT unit_cost FROM cost_lots WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$f]) === (int)$line['unit_cost'], json_encode($ret));

echo "\n=== K3: weighted average ===\n";
setMethod($T, 'average');
$a = product($T, $cat, 'Average', 5000);
move($T, $a, 10, 'purchase', 10000);
move($T, $a, 10, 'purchase', 20000);
check('10 at N100 and 10 at N200 average N150', Costing::average($T, $a) === '15000.0000', (string)Costing::average($T, $a));
[$r, $cogs] = sell($a, 5);
check('a sale of 5 costs 5 x N150', $r['success'] && $cogs === 75000, "cogs {$cogs}");
move($T, $a, 3, 'adjustment');
check('found stock comes in at the current average', Costing::average($T, $a) === '15000.0000');
SaleModel::void((int)$r['sale_id']);
check('a void puts the stock back at the cost it left at', Costing::average($T, $a) === '15000.0000' && abs($onHand($a) - 23) < 0.0001);
$z = product($T, $cat, 'From zero', 5000);
move($T, $z, 4, 'purchase', 7777);
check('from zero stock the average is the incoming cost', Costing::average($T, $z) === '7777.0000');
move($T, $a, 1, 'purchase', 1);
check('the average keeps four decimals of a kobo', Costing::average($T, $a) === bcdiv(bcadd(bcmul('23', '15000', 4), '1', 4), '24', 4), (string)Costing::average($T, $a));

echo "\n=== K4: switching method ===\n";
$sw = fn(string $from, string $to) => (function () use ($T, $from, $to) { try { return Costing::switchTo($T, $from, $to); } catch (RuntimeException $e) { return $e->getMessage(); } })();
check('a switch is refused while a business day is open', is_string($sw('average', 'fifo')));
Database::query("UPDATE business_days SET status = 'closed' WHERE tenant_id = ?", [$T]);
$res = $sw('average', 'fifo');
$aLot = Database::fetchOne('SELECT unit_cost, quantity_remaining FROM cost_lots WHERE product_id = ? AND quantity_remaining > 0', [$a]);
check('leaving average opens one lot per product at the average', is_array($res) && $aLot && (int)$aLot['unit_cost'] === (int)round((float)bcdiv(bcadd(bcmul('23', '15000', 4), '1', 4), '24', 4)) && abs((float)$aLot['quantity_remaining'] - $onHand($a)) < 0.0001, json_encode($res));
check('every older lot was closed first', (int)Database::fetchValue('SELECT COUNT(*) FROM cost_lots WHERE product_id = ? AND quantity_remaining > 0', [$f]) === 1);
$none = product($T, $cat, 'Empty', 5000);
Database::query('INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?, ?, 0)', [$T, $none]);
$sw('fifo', 'average'); $sw('average', 'fifo');
check('a product with no stock opens no lot', (int)Database::fetchValue('SELECT COUNT(*) FROM cost_lots WHERE product_id = ?', [$none]) === 0);
$sw('fifo', 'average');
check('leaving FIFO sets the average to the lots\' weighted cost', Costing::average($T, $f) !== null && Costing::average($T, $none) === null);

echo "\n=== K5: through the Settings page ===\n";
Database::query("UPDATE business_days SET status = 'open' WHERE tenant_id = ?", [$T]);
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']);
$page = http($port, 'GET', '/settings', $jo);
check('the Settings page offers the costing method', str_contains($page['body'], 'Costing method'));
$r = http($port, 'POST', '/settings', $jo, ['csrf_token' => token($page['body']), 'stock__costing' => 'simple', 'cash__variance_threshold' => '0']);
check('a switch with a day open is refused with a message', $r['status'] === 422 && str_contains($r['body'], 'Close the business day') && Costing::method($T) === 'average');
Database::query("UPDATE business_days SET status = 'closed' WHERE tenant_id = ?", [$T]);
$r = http($port, 'POST', '/settings', $jo, ['csrf_token' => token($page['body']), 'stock__costing' => 'simple', 'cash__variance_threshold' => '0']);
check('with the day closed the switch is saved and audited', $r['status'] === 303 && Costing::method($T) === 'simple' && (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'costing.switch'", [$T]) === 1);
stopTestServer($proc);
register_shutdown_function(fn() => Database::query('DELETE FROM cost_lots WHERE tenant_id = ?', [$T]));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
