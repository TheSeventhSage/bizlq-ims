<?php
/**
 * Stock movements gate: rich ledger rows, categories, the Stock Changes page, and a day-close "expected" that is the ledger.
 *
 *   A  every movement type is in exactly one category, with a readable name
 *   B  new ledger rows say who, what it refers to, and the balance right after
 *   C  category filter and summary agree with the ledger, and never cross businesses
 *   D  expected at day close is the ledger balance (today, an earlier day, a closed day)
 *   E  the page over real HTTP: category cards, filter, rich columns, CSV
 *
 *   php database/tests/movements_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = [];
function makeTenant(string $s): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES (?,?,'pro','override','smb')", ["__MOVES_TEST__ {$s}", "mv{$s}@bizlq.local"]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeUser(int $t, string $name): int {
    Database::query("INSERT INTO users (tenant_id, role_id, username, email, email_verified, password_hash) VALUES (?, ?, ?, ?, 1, ?)", [$t, ownerRole($t), $name, "{$name}@mv.test", password_hash('pw-123456', PASSWORD_BCRYPT)]);
    return (int)Database::lastInsertId();
}
function makeProduct(int $t, string $name): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'MvCat ' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,5000,10000,'pieces',0)", [$t, $c, $name]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,0)", [$t, $p]);
    return $p;
}
function onHand(int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]); }
register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['financial_ledger', 'sale_items', 'sales', 'stock_movements', 'closing_stock_records', 'opening_stock_records', 'business_days', 'inventory', 'products', 'categories', 'tenant_audit_log', 'users', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    try { Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'login:%'"); } catch (Throwable $e) {}
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'login:%'");

echo "\n=== A: categories ===\n";
$enum = Database::fetchOne("SHOW COLUMNS FROM stock_movements LIKE 'movement_type'")['Type'];
preg_match_all("/'([a-z_]+)'/", $enum, $m); $types = $m[1];
$owners = []; foreach (InventoryModel::CATEGORIES as $k => $c) foreach ($c['types'] as $t) $owners[$t][] = $k;
check('every movement type is in exactly one category', count(array_filter($types, fn($t) => count($owners[$t] ?? []) === 1)) === count($types), implode(',', array_filter($types, fn($t) => count($owners[$t] ?? []) !== 1)));
check('no category lists a type that does not exist', count(array_diff(array_keys($owners), $types)) === 0);
check('categoryOf agrees with the table', InventoryModel::categoryOf('sale') === 'sales' && InventoryModel::categoryOf('void') === 'sales' && InventoryModel::categoryOf('purchase') === 'received' && InventoryModel::categoryOf('return') === 'returns' && InventoryModel::categoryOf('cycle_count') === 'counts' && InventoryModel::categoryOf('transfer') === 'transfers' && InventoryModel::categoryOf('adjustment') === 'adjustments');
check('every type has a readable name', count(array_filter($types, fn($t) => !str_contains(InventoryModel::typeLabel($t), '_'))) === count($types));
check('a sale reference links to the sale, a goods receipt has a label', InventoryModel::referenceOf('sale', 42) === ['Sale #42', 'sales.php?action=view&id=42'] && InventoryModel::referenceOf('grn', 7)[0] === 'GRN #7' && InventoryModel::referenceOf(null, 7) === ['', null]);

echo "\n=== B: new rows are rich ===\n";
$T = makeTenant('a'); $uid = makeUser($T, 'mv_a'); $P = makeProduct($T, 'Frame');
$_SESSION['tenant_id'] = $T; $_SESSION['user_id'] = $uid;
BusinessDayModel::openDay();
Database::beginTransaction(); InventoryModel::postMovement($P, 20, 'adjustment', null, 'Initial stock on product creation', $T); Database::commit();
$s = SaleModel::create(date('Y-m-d'), [['product_id' => $P, 'quantity' => 3, 'unit_price' => 10000]]);
$rows = Database::fetchAll('SELECT * FROM stock_movements WHERE product_id = ? ORDER BY id', [$P]);
check('the adjustment records who made it and the balance after', count($rows) === 2 && (int)$rows[0]['created_by'] === $uid && (float)$rows[0]['balance_after'] === 20.0 && $rows[0]['reference_type'] === null);
check('the sale records who, the sale it belongs to and the balance after', (int)$rows[1]['created_by'] === $uid && (float)$rows[1]['balance_after'] === 17.0 && $rows[1]['reference_type'] === 'sale' && (int)$rows[1]['reference_id'] === (int)$s['sale_id']);
$chain = true; $run = 0.0; foreach ($rows as $r) { $run += (float)$r['quantity']; if (abs($run - (float)$r['balance_after']) > 0.001) $chain = false; }
check('balance after follows the running total of the ledger', $chain && abs($run - onHand($P)) < 0.001);
SaleModel::void((int)$s['sale_id']);
$v = Database::fetchOne("SELECT * FROM stock_movements WHERE product_id = ? AND movement_type = 'void'", [$P]);
check('a void goes back to the sale and the balance returns to 20', $v && $v['reference_type'] === 'sale' && (float)$v['balance_after'] === 20.0);
unset($_SESSION['user_id']);
Database::beginTransaction(); InventoryModel::postMovement($P, -1, 'adjustment', null, '[Spoilage] dropped', $T); Database::commit();
$sys = Database::fetchOne("SELECT created_by FROM stock_movements WHERE product_id = ? ORDER BY id DESC LIMIT 1", [$P]);
check('a change with nobody signed in is recorded as the system, not someone else', $sys['created_by'] === null);
$_SESSION['user_id'] = $uid;

echo "\n=== C: filter and summary agree with the ledger ===\n";
$P2 = makeProduct($T, 'Other thing');
Database::beginTransaction(); InventoryModel::postMovement($P2, 50, 'purchase', 9, 'GRN #9', $T); Database::commit();
SaleModel::create(date('Y-m-d'), [['product_id' => $P2, 'quantity' => 5, 'unit_price' => 10000]]);
$f = ['from' => date('Y-m-d'), 'to' => date('Y-m-d')];
$sum = InventoryModel::categorySummary($T, $f);
$totalRows = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_movements WHERE tenant_id = ?', [$T]);
check('the summary counts every row exactly once', array_sum(array_column($sum, 'count')) === $totalRows, array_sum(array_column($sum, 'count')) . ' vs ' . $totalRows);
$net = array_sum(array_column($sum, 'net')); $ledger = (float)Database::fetchValue('SELECT SUM(quantity) FROM stock_movements WHERE tenant_id = ?', [$T]);
check('the nets add up to the ledger total', abs($net - $ledger) < 0.001, "{$net} vs {$ledger}");
check('received shows the 50 in; sales show the 5 out', $sum['received']['in'] == 50.0 && $sum['sales']['out'] >= 5.0);
$onlySales = InventoryModel::allMovements($T, $f + ['category' => 'sales'], 1)['data'];
check('the sales view holds only sales and voids', $onlySales && count(array_filter($onlySales, fn($r) => !in_array($r['movement_type'], ['sale', 'void'], true))) === 0 && count($onlySales) === $sum['sales']['count']);
check('rows carry the person and a link-ready reference', (string)$onlySales[0]['done_by'] === 'mv_a' && $onlySales[0]['reference_type'] === 'sale');
check('a bad category is ignored, not an error', count(InventoryModel::allMovements($T, $f + ['category' => 'nope'], 1)['data']) === $totalRows);
$T2 = makeTenant('b'); $P3 = makeProduct($T2, 'Their thing');
Database::beginTransaction(); InventoryModel::postMovement($P3, 99, 'adjustment', null, 'theirs', $T2); Database::commit();
check('another business movements never show up', count(array_filter(InventoryModel::allMovements($T, $f, 1)['data'], fn($r) => (int)$r['tenant_id'] !== $T)) === 0 && array_sum(array_column(InventoryModel::categorySummary($T, $f), 'count')) === $totalRows);

echo "\n=== D: expected at day close is the ledger ===\n";
$P4 = makeProduct($T, 'Day-close item');
Database::beginTransaction(); InventoryModel::postMovement($P4, 20, 'adjustment', null, 'Initial stock', $T); Database::commit();
Database::query('UPDATE stock_movements SET created_at = GREATEST(NOW() - INTERVAL 5 MINUTE, CURDATE()) WHERE product_id = ?', [$P4]);
OpeningStockModel::saveBulk(date('Y-m-d'), [['product_id' => $P4, 'quantity' => 20, 'suggested_qty' => 20, 'reason' => '', 'custom_note' => '', 'notes' => '']]);
SaleModel::create(date('Y-m-d'), [['product_id' => $P4, 'quantity' => 13, 'unit_price' => 10000]]);
$exp = fn() => (function () use ($P4, $T) { foreach (ClosingStockModel::getForDate(date('Y-m-d'), $T) as $r) if ((int)$r['product_id'] === $P4) return (float)$r['expected_qty']; return null; })();
check('expected is 7, the same as on hand', abs($exp() - 7) < 0.001 && abs(onHand($P4) - 7) < 0.001, 'expected=' . $exp());
Database::beginTransaction(); InventoryModel::postMovement($P4, 5, 'adjustment', null, 'delivery', $T); Database::commit();
check('stock added later in the day is in expected (12)', abs($exp() - 12) < 0.001);
$yesterday = date('Y-m-d', strtotime('-1 day'));
$pastExp = (function () use ($P4, $T, $yesterday) { foreach (ClosingStockModel::getForDate($yesterday, $T) as $r) if ((int)$r['product_id'] === $P4) return (float)$r['expected_qty']; return null; })();
check('for an earlier day expected is the balance at the end of that day (0 before the item existed)', $pastExp !== null && abs($pastExp - 0) < 0.001, 'expected=' . var_export($pastExp, true));
ClosingStockModel::saveBulk(date('Y-m-d'), [['product_id' => $P4, 'physical_quantity' => 12, 'expected_quantity' => 12, 'notes' => '', 'reason' => '', 'custom_note' => '']]);
Database::query("UPDATE business_days SET status = 'closed' WHERE tenant_id = ? AND `date` = ?", [$T, date('Y-m-d')]);
Database::beginTransaction(); InventoryModel::postMovement($P4, -2, 'adjustment', null, 'after close', $T); Database::commit();
check('a closed day keeps the expected figure saved when it was closed', abs($exp() - 12) < 0.001 && abs(onHand($P4) - 10) < 0.001, 'expected=' . $exp() . ' on-hand=' . onHand($P4));

echo "\n=== E: the page over real HTTP ===\n";
[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
check('the test server started', $port > 0);
function http(int $port, string $path, string $jar): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    $raw = (string)curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return ['status' => $st, 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs)];
}
function loginAs(int $port, string $user, string $jar): void {
    $ch = curl_init("http://127.0.0.1:{$port}/login.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => 'pw-123456', 'csrf_token' => ims_login_token($port, $jar)]), CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    curl_exec($ch);
    unset($ch);
}
$jar = tempnam(sys_get_temp_dir(), 'mvjar'); loginAs($port, 'mv_a', $jar);
$q = '?from=' . date('Y-m-d') . '&to=' . date('Y-m-d');
$r = http($port, '/movements.php' . $q, $jar);
check('the page opens with a card for every category', $r['status'] === 200 && count(array_filter(array_column(InventoryModel::CATEGORIES, 'label'), fn($l) => str_contains($r['body'], $l))) === 6);
check('a sale row links to its sale', str_contains($r['body'], 'Frame') && str_contains($r['body'], 'sales.php?action=view&amp;id=' . (int)$s['sale_id']));
check('the table has the rich columns', str_contains($r['body'], 'Balance after') && str_contains($r['body'], 'Done by') && str_contains($r['body'], 'What happened') && str_contains($r['body'], 'mv_a'));
$rs = http($port, '/movements.php' . $q . '&cat=received', $jar);
check('the Stock received view shows the receipt and not the sales', str_contains($rs['body'], 'GRN #9') && !str_contains($rs['body'], 'Sale #'));
$rc = http($port, '/movements.php' . $q . '&cat=sales', $jar);
check('the Sales view shows sales and not the receipt', str_contains($rc['body'], 'Sale #') && !str_contains($rc['body'], 'GRN #9'));
$csv = http($port, '/movements.php' . $q . '&export=1', $jar);
check('the CSV carries category, balance after and who did it', str_contains($csv['head'], 'text/csv') && str_contains($csv['body'], 'Category,Type,Change,Balance after,Reference,Done by'));
$jarB = tempnam(sys_get_temp_dir(), 'mvjar'); makeUser($T2, 'mv_b'); loginAs($port, 'mv_b', $jarB);
check('another business sees none of this', !str_contains(http($port, '/movements.php' . $q, $jarB)['body'], 'Frame'));
check('not signed in is sent to sign in', in_array(http($port, '/movements.php', tempnam(sys_get_temp_dir(), 'mvjar'))['status'], [301, 302, 303], true));
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
