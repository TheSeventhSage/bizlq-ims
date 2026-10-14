<?php
// Gate: document sequences (F-052), ledger locations and receipt numbers.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Finance\{Ledger, Sequences};

// Child mode: take numbers in a loop, print them.
if (($argv[1] ?? '') === 'child') {
    $out = [];
    for ($i = 0; $i < (int)$argv[3]; $i++) {
        Database::beginTransaction();
        $n = Sequences::next((int)$argv[2], 'invoice');
        if ($i % 7 === 3) { Database::rollback(); continue; }
        $out[] = $n; Database::commit();
    }
    echo json_encode($out); exit(0);
}

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
register_shutdown_function(fn() => Database::query('DELETE FROM document_sequences WHERE tenant_id = ?', [$T]));

echo "\n=== F1: sequences ===\n";
Database::beginTransaction(); $a = Sequences::next($T, 'invoice'); $b = Sequences::next($T, 'invoice'); Database::commit();
check('numbers start at 1 and go up by one', $a === 'INV-000001' && $b === 'INV-000002', "{$a} {$b}");
Database::beginTransaction(); $gone = Sequences::next($T, 'invoice'); Database::rollback();
Database::beginTransaction(); $c = Sequences::next($T, 'invoice'); Database::commit();
check('a rollback gives the number back, so there is no gap', $gone === 'INV-000003' && $c === 'INV-000003', "{$gone} then {$c}");
try { Sequences::next($T, 'invoice'); $outside = true; } catch (LogicException) { $outside = false; }
check('a number cannot be taken outside a transaction', !$outside);
Database::beginTransaction(); $r1 = Sequences::next($T, 'receipt'); Database::commit();
check('each kind counts on its own', $r1 === 'RCP-000001');
$X = roleBusiness('enterprise')[0];
Database::beginTransaction(); $x1 = Sequences::next($X, 'invoice'); Database::commit();
Database::query('DELETE FROM document_sequences WHERE tenant_id = ?', [$X]);
$_SESSION['tenant_id'] = $T;
check('each business counts on its own', $x1 === 'INV-000001');

echo "\n=== F2: two processes at once ===\n";
$procs = [];
foreach ([1, 2, 3] as $k) $procs[$k] = proc_open([PHP_BINARY, __FILE__, 'child', (string)$T, '60'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$k], null, array_merge(getenv(), ['IMS_TEST_DB' => DB_NAME]));
$all = [];
foreach ($procs as $k => $p) { $lines = preg_split('/\R/', trim((string)stream_get_contents($pipes[$k][1]))); $all = array_merge($all, json_decode((string)end($lines), true) ?? []); proc_close($p); }
$nums = array_map(fn($s) => (int)substr($s, 4), $all); sort($nums);
check('three processes never share a number', count($nums) === count(array_unique($nums)) && count($nums) > 100, count($nums) . ' numbers');
check('and leave no gaps despite rollbacks', $nums === range(4, 3 + count($nums)), 'first ' . ($nums[0] ?? '-') . ' last ' . end($nums));

echo "\n=== F3: ledger and receipts ===\n";
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Fin cat']);
$cat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Fin item', 100, 300, 'x')", [$T, $cat]);
$p = (int)Database::lastInsertId();
Database::beginTransaction(); InventoryModel::postMovement($p, 10, 'adjustment', null, 'stock', $T); Database::commit();
BusinessDayModel::openDay();
$s1 = SaleModel::create(date('Y-m-d'), [['product_id' => $p, 'quantity' => 1, 'unit_price' => 300]]);
$s2 = SaleModel::create(date('Y-m-d'), [['product_id' => $p, 'quantity' => 1, 'unit_price' => 300]]);
$rc = array_column(Database::fetchAll('SELECT receipt_number FROM sales WHERE id IN (?, ?) ORDER BY id', [$s1['sale_id'], $s2['sale_id']]), 'receipt_number');
check('sales get per-business receipt numbers in order', $rc === ['RCP-000002', 'RCP-000003'], implode(',', $rc));
$main = (int)LocationModel::mainId($T);
check('every ledger row of a sale names its location (Main here)', (int)Database::fetchValue('SELECT COUNT(*) FROM financial_ledger WHERE tenant_id = ? AND reference_id = ? AND location_id = ?', [$T, $s1['sale_id'], $main]) === 2);
try { Ledger::post($T, 'bonus', 1, 'x', null, date('Y-m-d'), 'x'); $bad = true; } catch (InvalidArgumentException) { $bad = false; }
check('an unknown ledger type is refused', !$bad);
$noLoc = (int)Database::fetchValue('SELECT COUNT(*) FROM financial_ledger WHERE tenant_id = ? AND location_id IS NULL', [$T]);
check('no ledger row of this business lacks a location', $noLoc === 0, "{$noLoc} without");

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
