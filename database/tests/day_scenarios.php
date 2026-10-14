<?php
// Gate: the business day (RV-11, RV-23, RV-25, RV-02, F-059).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Day\Day;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$fails = function (callable $f): string { try { $f(); return ''; } catch (RuntimeException $e) { return $e->getMessage(); } };
[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Day cat']);
$cat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Day item', 100, 300, 'x')", [$T, $cat]);
$p = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Day item 2', 100, 300, 'x')", [$T, $cat]);
$p2 = (int)Database::lastInsertId();
Database::beginTransaction(); InventoryModel::postMovement($p, 20, 'adjustment', null, 'stock', $T); InventoryModel::postMovement($p2, 5, 'adjustment', null, 'stock', $T); Database::commit();
$today = date('Y-m-d'); $yesterday = date('Y-m-d', strtotime('-1 day'));
$onHand = fn(int $id) => (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$id]);

echo "\n=== D1: a day trades past midnight (RV-11) ===\n";
Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', NOW() - INTERVAL 6 HOUR)", [$T, $yesterday]);
$s = SaleModel::create($today, [['product_id' => $p, 'quantity' => 1, 'unit_price' => 300]]);
check('a sale after midnight goes to the still-open day', $s['success'] && Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$s['sale_id']]) === $yesterday, json_encode($s));
check('the business date is the open day, not the calendar', Day::businessDate($T, $today) === $yesterday);
$v = SaleModel::void((int)$s['sale_id']);
check('that sale can still be voided in the same business day', $v['success'], json_encode($v));
check('a day cannot be opened while another is open', str_contains($fails(fn() => Day::open($T, $today)), 'already open'));

echo "\n=== D2: closing (RV-23, RV-02) ===\n";
Database::beginTransaction(); InventoryModel::postMovement($p, -2, 'adjustment', null, 'after the page was drawn', $T); Database::commit();
$r = Day::close($T, $yesterday, [$p => '17', $p2 => '']);
$rec = Database::fetchOne('SELECT physical_quantity, expected_quantity, variance FROM closing_stock_records WHERE product_id = ? AND record_date = ?', [$p, $yesterday]);
check('expected is the stock at save time (18), not when the page was drawn', (float)$rec['expected_quantity'] === 18.0 && (float)$rec['variance'] === -1.0 && $onHand($p) === 17.0, json_encode($rec));
$blank = Database::fetchOne('SELECT physical_quantity, variance FROM closing_stock_records WHERE product_id = ? AND record_date = ?', [$p2, $yesterday]);
check('a blank count is "not counted": no figure, no variance, stock unchanged', $blank['physical_quantity'] === null && $blank['variance'] === null && $onHand($p2) === 5.0);
check('the close reports counted and not counted', $r === ['counted' => 1, 'not_counted' => 1], json_encode($r));
$s2 = SaleModel::create($today, [['product_id' => $p, 'quantity' => 1, 'unit_price' => 300]]);
check('with no day open a sale is refused inside the service, not only by the page', !$s2['success'] && str_contains($s2['error'], 'No active business day'), json_encode($s2));
check('a closed day cannot be closed again', str_contains($fails(fn() => Day::close($T, $yesterday)), 'not open'));
check('a bad count is refused', str_contains($fails(function () use ($T, $today, $p) { Day::open($T, $today); Day::close($T, $today, [$p => '1,5']); }), 'number'));

echo "\n=== D3: reopening (RV-25) ===\n";
Day::close($T, $today);
check('opening again does not revive a closed day', str_contains($fails(fn() => Day::open($T, $today)), 'already closed'));
check('yesterday cannot be reopened once today exists', str_contains($fails(fn() => Day::reopen($T, $yesterday)), 'later day'));
check('today, the latest day, can be reopened', $fails(fn() => Day::reopen($T, $today)) === '' && BusinessDayModel::isOpen($T));
Day::close($T, $today);

echo "\n=== D4: over HTTP ===\n";
[$proc, $port] = startTestServer();
$jc = login($port, $users['Cashier']); $jo = login($port, $users['Owner']);
$page = http($port, 'GET', "/closing_stock.php?gate=1&date={$today}", $jo);
check('the Owner sees a Reopen button for a closed day', $page['status'] === 200 && str_contains($page['body'], 'Reopen the day') && str_contains($page['body'], 'data-confirm'));
$tc = token(http($port, 'GET', '/index.php', $jc)['body']);
$r = http($port, 'POST', '/closing_stock.php', $jc, ['csrf_token' => $tc, 'action' => 'reopen', 'record_date' => $today]);
check('a Cashier cannot reopen a day (no day.reopen)', $r['status'] === 403 && !BusinessDayModel::isOpen($T));
$r = http($port, 'POST', '/closing_stock.php', $jo, ['csrf_token' => token($page['body']), 'action' => 'reopen', 'record_date' => $today]);
check('the Owner reopens it, and it is audited', $r['status'] === 302 && BusinessDayModel::isOpen($T) && (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'day.reopen'", [$T]) === 1);
$form = http($port, 'GET', "/closing_stock.php?gate=1&date={$today}", $jo)['body'];
check('the closing form starts blank and does not require a count', str_contains($form, 'placeholder="Not counted"') && !preg_match('/name="physical_qty\[\d+\]"[^>]*required/', $form) && !preg_match('/name="physical_qty\[' . $p . '\]"[^>]*value="\d/', $form));
$jsm = login($port, roleBusiness('smb')[1]['Owner']);
$sp = http($port, 'GET', '/settings', $jsm);
$r = http($port, 'POST', '/settings', $jsm, ['csrf_token' => token($sp['body']), 'day__mode' => 'continuous', 'cash__variance_threshold' => '0']);
check('a small shop cannot switch to continuous mode', $r['status'] === 422 && str_contains($r['body'], 'Enterprise'));
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
