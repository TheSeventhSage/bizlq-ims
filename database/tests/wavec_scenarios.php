<?php
// Gate: the Wave C review findings, with parallel processes where the finding was a race.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Day\Day;
use Ims\Modules\Stock\Stock;

if (($argv[1] ?? '') === 'child') {
    $_SESSION['tenant_id'] = (int)$argv[3];
    $_SESSION['user_id'] = (int)$argv[4];
    $a = json_decode($argv[2], true);
    $out = [];
    if ($a['do'] === 'sell') {
        for ($i = 0; $i < $a['n']; $i++) {
            $r = SaleModel::create(date('Y-m-d'), array_map(fn($p) => ['product_id' => $p, 'quantity' => 1, 'unit_price' => 1000], $a['order']));
            $out[] = $r['success'] ? 'ok' : $r['error'];
        }
    } elseif ($a['do'] === 'void') {
        $r = SaleModel::void($a['sale']);
        $out[] = $r['success'] ? 'ok' : $r['error'];
    }
    echo json_encode($out); exit(0);
}

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function spawn(array $args, int $T, int $U, array &$pipes, int $k) {
    return proc_open([PHP_BINARY, __FILE__, 'child', json_encode($args), (string)$T, (string)$U], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$k], null, array_merge(getenv(), ['IMS_TEST_DB' => DB_NAME]));
}
function collect(array $procs, array $pipes): array {
    $all = [];
    foreach ($procs as $k => $p) { $lines = preg_split('/\R/', trim((string)stream_get_contents($pipes[$k][1]))); $all[$k] = json_decode((string)end($lines), true) ?? ['no output']; proc_close($p); }
    return $all;
}
[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
$owner = (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$users['Owner']]);
$_SESSION['user_id'] = $owner;
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Fix cat']);
$cat = (int)Database::lastInsertId();
$mk = function (string $n) use ($T, $cat) {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 100, 1000, 'x')", [$T, $cat, $n]);
    $p = (int)Database::lastInsertId();
    Database::beginTransaction(); InventoryModel::postMovement($p, 500, 'purchase', null, 'stock', $T, null, 100); Database::commit();
    return $p;
};
[$p1, $p2, $p3] = [$mk('A'), $mk('B'), $mk('C')];
$onHand = fn(int $p) => (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]);
BusinessDayModel::openDay();

echo "\n=== W1: carts in opposite order do not deadlock ===\n";
$pipes = []; $procs = [];
foreach ([[$p1, $p2, $p3], [$p3, $p2, $p1], [$p2, $p3, $p1], [$p1, $p3, $p2]] as $k => $order) $procs[$k] = spawn(['do' => 'sell', 'n' => 12, 'order' => $order], $T, $owner, $pipes, $k);
$res = collect($procs, $pipes);
$flat = array_merge(...array_values($res));
$bad = array_values(array_filter($flat, fn($x) => $x !== 'ok'));
check('48 sales from four processes with different cart orders all succeed', count($flat) === 48 && !$bad, count($bad) . ' failed: ' . implode(' | ', array_slice($bad, 0, 2)));
check('stock equals the ledger after them', abs($onHand($p1) - (500 - 48)) < 0.0001 && abs($onHand($p1) - (float)Database::fetchValue('SELECT SUM(quantity) FROM stock_movements WHERE product_id = ?', [$p1])) < 0.0001);

echo "\n=== W2: a sale is voided once, under the day and sale locks ===\n";
$s = SaleModel::create(date('Y-m-d'), [['product_id' => $p1, 'quantity' => 5, 'unit_price' => 1000]]);
$before = $onHand($p1);
$pipes = []; $procs = [];
foreach ([0, 1, 2, 3] as $k) $procs[$k] = spawn(['do' => 'void', 'sale' => (int)$s['sale_id']], $T, $owner, $pipes, $k);
$res = collect($procs, $pipes);
$oks = count(array_filter(array_merge(...array_values($res)), fn($x) => $x === 'ok'));
check('four parallel voids of one sale: exactly one succeeds', $oks === 1, json_encode($res));
check('stock came back once (5), and the ledger nets to zero', abs($onHand($p1) - ($before + 5)) < 0.0001 && (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'revenue' AND reference_type = 'sale' AND reference_id = ?", [$T, $s['sale_id']]) === 0);

echo "\n=== W3: counts ===\n";
$main = (int)LocationModel::mainId($T);
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Shop 2', 0, 1)", [$T]);
$shop = (int)Database::lastInsertId();
TransferModel::transfer($p2, $main, $shop, 60, 'move', $T);
$msg = '';
try { Database::beginTransaction(); Stock::count($T, $p2, 30, 'cycle_count', null, 'bad'); Database::commit(); } catch (RuntimeException $e) { Database::rollback(); $msg = $e->getMessage(); }
check('a count of the whole product below what other locations hold is refused', str_contains($msg, 'held at other locations') && abs(LocationModel::productQtyAt($p2, $main) - ($onHand($p2) - 60)) < 0.0001, $msg);
$msg = '';
try { Database::beginTransaction(); Stock::count($T, $p2, -1, 'cycle_count', null, 'neg'); Database::commit(); } catch (RuntimeException $e) { Database::rollback(); $msg = $e->getMessage(); }
check('a negative count is a clear refusal', str_contains($msg, 'negative'), $msg);
$msg = '';
try { Database::beginTransaction(); Stock::post($T, $p2, 99999999999, 'adjustment', null, 'huge'); Database::commit(); } catch (RuntimeException $e) { Database::rollback(); $msg = $e->getMessage(); }
check('an oversize quantity is refused, not clamped', str_contains($msg, 'too large'), $msg);

echo "\n=== W4: other businesses' products ===\n";
[$X] = roleBusiness('enterprise'); $_SESSION['tenant_id'] = $T;
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$X, 'X cat']);
$xc = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Theirs', 1, 2, 'x')", [$X, $xc]);
$theirs = (int)Database::lastInsertId();
Database::query("UPDATE business_days SET status = 'closed' WHERE tenant_id = ?", [$T]);
$msg = '';
try { Day::open($T, date('Y-m-d', strtotime('+1 day')), [$theirs => '5']); } catch (RuntimeException $e) { $msg = $e->getMessage(); }
check('an opening count naming another business\'s product is refused', str_contains($msg, 'not yours') && !Database::fetchValue('SELECT 1 FROM inventory WHERE product_id = ?', [$theirs]), $msg);
$msg = '';
try { Database::beginTransaction(); Stock::post($T, $theirs, 1, 'adjustment', null, 'x'); Database::commit(); } catch (RuntimeException $e) { Database::rollback(); $msg = $e->getMessage(); }
check('the Stock writer itself refuses a product of another business', str_contains($msg, 'Unknown product'), $msg);

echo "\n=== W5: closing keeps the reason and note ===\n";
Database::query("DELETE FROM business_days WHERE tenant_id = ?", [$T]);
$d = date('Y-m-d');
Day::open($T, $d);
Day::close($T, $d, [$p3 => (string)($onHand($p3) - 2)], [], [$p3 => ['reason' => 'Spoilage / Damage', 'note' => 'rats']]);
$rec = Database::fetchOne('SELECT edit_reason, edit_note FROM closing_stock_records WHERE product_id = ? AND record_date = ?', [$p3, $d]);
check('the variance reason and explanation are stored', $rec === ['edit_reason' => 'Spoilage / Damage', 'edit_note' => 'rats'], json_encode($rec));

echo "\n=== W6: a stale open day does not date continuous-mode sales ===\n";
Database::query("UPDATE tenants SET operating_mode = 'continuous' WHERE id = ?", [$T]);
Database::query("DELETE FROM business_days WHERE tenant_id = ?", [$T]);
Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', NOW())", [$T, date('Y-m-d', strtotime('-3 days'))]);
check('the business date is today in continuous mode', Day::businessDate($T, date('Y-m-d')) === date('Y-m-d'));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
