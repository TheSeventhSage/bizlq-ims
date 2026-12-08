<?php
// Gate: serial numbers from stock-in to sale, return, void and lookup.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Bizlq\Core\Money;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $u] = roleBusiness('enterprise');
setting($T, 'day.mode', 'auto');
register_shutdown_function(function () use ($T) {
    foreach (['serial_events', 'product_serials', 'sale_cost_lots', 'sale_tenders', 'sale_items', 'sales', 'financial_ledger', 'cost_lots'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE tenant_id = ?", [$T]); } catch (Throwable) {}
    }
});
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Phones']);
$cat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, track_serials) VALUES (?, ?, 'Phone X', 10000000, 15000000, 'pcs', 1)", [$T, $cat]);
$P = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Charger', 100000, 200000, 'pcs')", [$T, $cat]);
$C = (int)Database::lastInsertId();
\Ims\Modules\Stock\Stock::post($T, $C, 10, 'purchase', null, 'stock', null, 100000);
$onHand = fn(int $p) => (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]);
$unit = fn(string $s) => Database::fetchOne('SELECT status, sale_id FROM product_serials WHERE tenant_id = ? AND serial = ?', [$T, $s]) ?? [];
$events = fn(string $s) => array_column(Database::fetchAll('SELECT e.event FROM serial_events e JOIN product_serials s ON s.id = e.serial_id WHERE s.tenant_id = ? AND s.serial = ? ORDER BY e.id', [$T, $s]), 'event');
$lastSale = fn() => (int)Database::fetchValue('SELECT MAX(id) FROM sales WHERE tenant_id = ?', [$T]);

[$proc, $port] = startTestServer();
$jo = login($port, $u['Owner']);
$jc = login($port, $u['Cashier']);

echo "\n=== N1: the product setting ===\n";
$form = http($port, 'GET', "/products/{$P}/edit", $jo);
check('the product form offers serial tracking, on for this product', $form['status'] === 200 && str_contains($form['body'], 'Track serial numbers') && (bool)preg_match('/name="track_serials"[^>]*checked/', $form['body']), (string)$form['status']);

echo "\n=== N2: stock-in takes one serial per unit ===\n";
$ti = token(http($port, 'GET', '/stock_intake.php', $jo)['body']);
$in = fn(array $f) => json_decode(http($port, 'POST', '/stock_intake.php', $jo, $f + ['ajax' => 'receive', 'csrf_token' => $ti, 'product_id' => $P, 'unit_cost' => '100000'])['body'], true) ?? [];
$r = $in(['serials' => "IMEI-001\nIMEI-002\nIMEI-003\n IMEI-004 "]);
check('four serials bring in four units', !empty($r['success']) && $onHand($P) === 4.0 && ($r['quantity'] ?? 0) === 4, json_encode($r));
check('each unit is in stock with a received event', ($unit('IMEI-004')['status'] ?? '') === 'in_stock' && $events('IMEI-001') === ['received']);
$r = $in(['serials' => "IMEI-005\nIMEI-001"]);
check('a serial already in stock is refused, and nothing is added', empty($r['success']) && str_contains($r['error'] ?? '', 'IMEI-001') && $onHand($P) === 4.0 && !$unit('IMEI-005'), json_encode($r));
$r = $in(['serials' => '', 'quantity' => '3']);
check('a serial product cannot come in without serials', empty($r['success']) && $onHand($P) === 4.0, json_encode($r));
$r = $in(['serials' => "IMEI-009\nimei-009"]);
check('the same serial twice in one entry is refused', empty($r['success']) && str_contains($r['error'] ?? '', 'twice'), json_encode($r));

echo "\n=== N3: the till ===\n";
$ts = token(http($port, 'GET', '/sales.php?action=new', $jc)['body']);
$sell = fn(array $items) => http($port, 'POST', '/sales.php', $jc, ['csrf_token' => $ts, 'action' => 'create_sale', 'payment_method' => 'cash', 'idem_key' => 'sn-' . uniqid(), 'items' => $items]);
$n0 = $lastSale();
$sell([['product_id' => $P, 'quantity' => '2', 'unit_price' => Money::input(15000000)]]);
check('a serial product is not sold without its serials', $lastSale() === $n0 && $onHand($P) === 4.0);
$sell([['product_id' => $P, 'quantity' => '2', 'unit_price' => Money::input(15000000), 'serials' => 'IMEI-001']]);
check('the serial count must match the quantity', $lastSale() === $n0);
$r = $sell([['product_id' => $P, 'quantity' => '2', 'unit_price' => Money::input(15000000), 'serials' => "IMEI-001\nIMEI-002"], ['product_id' => $C, 'quantity' => '1', 'unit_price' => Money::input(200000)]]);
$S1 = $lastSale();
check('two phones sell with their serials, beside an untracked item', $S1 > $n0 && $onHand($P) === 2.0 && ($unit('IMEI-002')['status'] ?? '') === 'sold' && (int)$unit('IMEI-002')['sale_id'] === $S1, $r['location']);
$rc = http($port, 'GET', "/sales.php?action=receipt&id={$S1}", $jc)['body'];
check('the receipt prints the serials', str_contains($rc, 'S/N: IMEI-001, IMEI-002'));
check('the sale page shows them too', str_contains(http($port, 'GET', "/sales.php?action=view&id={$S1}", $jo)['body'], 'IMEI-001, IMEI-002'));
$r = $sell([['product_id' => $P, 'quantity' => '1', 'unit_price' => Money::input(15000000), 'serials' => 'IMEI-001']]);
$err = http($port, 'GET', '/sales.php?action=new', $jc)['body'];
check('a serial already sold is refused, naming its sale', $lastSale() === $S1 && str_contains($err, 'IMEI-001 was already sold on Sale #' . $S1));
$hit = json_decode(http($port, 'GET', '/sales.php?ajax=scan&code=IMEI-003', $jc)['body'], true);
check('scanning a serial at the till finds its product', ($hit['product_id'] ?? 0) === $P && ($hit['serial'] ?? '') === 'IMEI-003', json_encode($hit));
$list = json_decode(http($port, 'GET', "/sales.php?ajax=serials&pid={$P}", $jc)['body'], true);
check('the till lists the serials in stock', ($list['serials'] ?? []) === ['IMEI-003', 'IMEI-004'], json_encode($list));
$sell([['product_id' => $P, 'quantity' => '1', 'unit_price' => Money::input(15000000), 'serials' => 'OLD-777']]);
check('stock from before tracking sells by typing its serial, marked as not received', ($unit('OLD-777')['status'] ?? '') === 'sold'
    && Database::fetchValue("SELECT e.note FROM serial_events e JOIN product_serials s ON s.id = e.serial_id WHERE s.tenant_id = ? AND s.serial = 'OLD-777'", [$T]) === 'Not received on record',
    json_encode(Database::fetchAll("SELECT e.* FROM serial_events e JOIN product_serials s ON s.id = e.serial_id WHERE s.serial = 'OLD-777'")));
$r = SaleModel::create(date('Y-m-d'), [['product_id' => $P, 'quantity' => 1, 'unit_price' => 15000000]]);
check('other channels (online orders, API) still sell without serials', !empty($r['success']), json_encode($r));

echo "\n=== N4: returns and voids ===\n";
$rf = http($port, 'GET', "/returns.php?action=new&sale_id={$S1}", $jo)['body'];
check('the return form asks which serials came back', str_contains($rf, 'Which serial numbers came back?') && str_contains($rf, 'value="IMEI-002"'));
$tr = token($rf);
$items = array_column(Database::fetchAll('SELECT id, product_id FROM sale_items WHERE sale_id = ?', [$S1]), 'id', 'product_id');
$ret = fn(array $lines) => http($port, 'POST', '/returns.php', $jo, ['csrf_token' => $tr, 'sale_id' => $S1, 'refund_method' => 'cash', 'reason' => 'faulty', 'lines' => $lines]);
$ret([$items[$P] => ['quantity' => '1']]);
check('a return of a serial line must name the serial', !Database::fetchValue('SELECT 1 FROM `returns` WHERE sale_id = ?', [$S1]));
$ret([$items[$P] => ['serials' => ['IMEI-002']]]);
check('the named serial comes back to stock', ($unit('IMEI-002')['status'] ?? '') === 'in_stock' && $events('IMEI-002') === ['received', 'sold', 'returned'] && ($unit('IMEI-001')['status'] ?? '') === 'sold',
    json_encode($events('IMEI-002')));
check('the reprinted receipt still shows what was sold', str_contains(http($port, 'GET', "/sales.php?action=receipt&id={$S1}", $jc)['body'], 'S/N: IMEI-001, IMEI-002'));
$sell([['product_id' => $P, 'quantity' => '1', 'unit_price' => Money::input(15000000), 'serials' => 'IMEI-003']]);
$S2 = $lastSale();
$tv = token(http($port, 'GET', "/sales.php?action=view&id={$S2}", $jo)['body']);
http($port, 'POST', '/sales.php', $jo, ['csrf_token' => $tv, 'action' => 'void', 'sale_id' => $S2]);
check('voiding a sale puts its serial back', Database::fetchValue('SELECT status FROM sales WHERE id = ?', [$S2]) === 'cancelled' && ($unit('IMEI-003')['status'] ?? '') === 'in_stock' && array_slice($events('IMEI-003'), -1) === ['voided']);

echo "\n=== N5: adjustments ===\n";
$ta = token(http($port, 'GET', '/inventory.php', $jo)['body']);
$now = fmt_qty($onHand($P), false);
$adj = fn(array $f) => http($port, 'POST', '/inventory.php', $jo, $f + ['csrf_token' => $ta, 'product_id' => $P, 'seen' => $now]);
$adj(['count' => (string)($onHand($P) - 1), 'reason' => 'missing', 'serials' => "IMEI-004\nIMEI-002"]);
check('the named serials must match the units removed', fmt_qty($onHand($P), false) === $now);
$adj(['count' => (string)($onHand($P) - 1), 'reason' => 'missing', 'serials' => 'IMEI-004']);
check('a missing unit is removed by its serial', ($unit('IMEI-004')['status'] ?? '') === 'removed' && fmt_qty($onHand($P) + 1, false) === $now);
$on = json_decode(http($port, 'GET', "/inventory.php?ajax=onhand&pid={$P}", $jo)['body'], true);
check('the adjust sheet knows the product tracks serials', ($on['sn'] ?? null) === true, json_encode($on));

echo "\n=== N6: finding a serial ===\n";
$pg = http($port, 'GET', '/serials.php?q=IMEI-001', $jc);
check('a cashier can look up a sold serial and see the sale', $pg['status'] === 200 && str_contains($pg['body'], 'Phone X') && str_contains($pg['body'], 'Sold') && str_contains($pg['body'], 'Sale #' . $S1), (string)$pg['status']);
check('an unknown serial says so in one line', str_contains(http($port, 'GET', '/serials.php?q=NOPE-1', $jc)['body'], 'No unit has the serial'));
check('the Stock page links to the lookup', str_contains(http($port, 'GET', '/inventory.php', $jo)['body'], '/serials.php'));
echo "\n=== N7: stock-in adds a product from a new code ===\n";
$miss = json_decode(http($port, 'GET', '/stock_intake.php?ajax=scan&code=6151234500017', $jo)['body'], true);
check('an unknown code is reported as new', !empty($miss['unknown']), json_encode($miss));
$page = http($port, 'GET', '/stock_intake.php', $jo)['body'];
check('the page offers to add it as a new product', str_contains($page, 'Add it as a new product') && str_contains($page, 'Add and scan next'));
$mk = fn(array $f, string $jar) => json_decode(http($port, 'POST', '/stock_intake.php', $jar, $f + ['ajax' => 'create', 'csrf_token' => $ti, 'code' => '6151234500017'])['body'], true) ?? [];
$r = $mk(['name' => '', 'category_id' => (string)$cat, 'selling_price' => '500', 'cost_price' => '300', 'quantity' => '12'], $jo);
check('a new product needs a name, and nothing is saved', empty($r['success']) && !empty($r['errors']['name']) && !Database::fetchValue("SELECT 1 FROM products WHERE tenant_id = ? AND sku = '6151234500017'", [$T]), json_encode($r));
$r = $mk(['name' => 'Bottled water', 'category_id' => (string)$cat, 'selling_price' => '500', 'cost_price' => '300', 'quantity' => '12'], $jo);
$NP = (int)Database::fetchValue("SELECT id FROM products WHERE tenant_id = ? AND sku = '6151234500017'", [$T]);
check('the scan creates the product with its code, prices and stock', !empty($r['success']) && $NP > 0 && $onHand($NP) === 12.0
    && (int)Database::fetchValue('SELECT cost_price FROM products WHERE id = ?', [$NP]) === 30000
    && Database::fetchValue("SELECT movement_type FROM stock_movements WHERE product_id = ? ORDER BY id DESC LIMIT 1", [$NP]) === 'intake', json_encode($r));
$again = json_decode(http($port, 'GET', '/stock_intake.php?ajax=scan&code=6151234500017', $jo)['body'], true);
check('scanning the code again finds the new product', ($again['product_id'] ?? 0) === $NP);
check('the same code cannot make a second product', empty($mk(['name' => 'Twin', 'category_id' => (string)$cat, 'selling_price' => '1', 'cost_price' => '1', 'quantity' => '1'], $jo)['success']));
$tc = token(http($port, 'GET', '/stock_intake.php', $jc)['body']);
$rc = json_decode(http($port, 'POST', '/stock_intake.php', $jc, ['ajax' => 'create', 'csrf_token' => $tc, 'code' => 'NEW-CASHIER', 'name' => 'X', 'category_id' => (string)$cat, 'selling_price' => '1', 'cost_price' => '1', 'quantity' => '1'])['body'] ?? '', true) ?? [];
check('someone without product rights cannot add products this way', empty($rc['success']) && !Database::fetchValue("SELECT 1 FROM products WHERE tenant_id = ? AND sku = 'NEW-CASHIER'", [$T]), json_encode($rc));
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
