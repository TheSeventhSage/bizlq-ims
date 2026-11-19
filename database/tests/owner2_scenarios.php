<?php
// Gate: owner batches 2-5: days, count, brand, sales.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Day\Day;
use Ims\Modules\Settings\Branding;

// Worker mode: one rollover or sale at a set instant.
if (($argv[1] ?? '') === 'worker') {
    $_SESSION['tenant_id'] = (int)$argv[3];
    while (microtime(true) < (float)$argv[5]) usleep(2000);
    try {
        if ($argv[2] === 'roll') Day::rollover((int)$argv[3], date('Y-m-d'));
        else { $r = SaleModel::create(date('Y-m-d'), [['product_id' => (int)$argv[4], 'quantity' => 1, 'unit_price' => 30000]]); if (!$r['success']) throw new RuntimeException($r['error']); }
        echo 'ok';
    } catch (Throwable $e) { echo 'err: ' . $e->getMessage(); }
    exit;
}

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = [];
$logoDir = UPLOAD_PATH . '/logos';
$logosBefore = is_dir($logoDir) ? glob($logoDir . '/*') : null;
register_shutdown_function(function () use (&$made, $logoDir, $logosBefore) {
    foreach ($made as $t) foreach (['financial_ledger', 'return_lines', 'returns', 'credit_notes', 'invoice_payments', 'invoices', 'sale_tenders', 'sale_items', 'sales', 'closing_stock_records', 'opening_stock_records',
                                    'stock_by_location', 'cost_lots', 'product_uoms', 'customers', 'user_locations', 'upgrade_sessions', 'tier_snapshots'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE tenant_id = ?", [$t]); } catch (Throwable) {}
    }
    foreach (array_diff(is_dir($logoDir) ? glob($logoDir . '/*') : [], $logosBefore ?? []) as $f) @unlink($f);
    if ($logosBefore === null && is_dir($logoDir) && !glob($logoDir . '/*')) @rmdir($logoDir);
});
function biz(string $tier, string $mode): array {
    global $made; $b = roleBusiness($tier); $made[] = $b[0];
    Database::query('UPDATE tenants SET operating_mode = ? WHERE id = ?', [$mode, $b[0]]);
    return $b;
}
function item(int $t, string $name, float $qty, int $price = 30000, int $cost = 10000, ?int $cat = null): int {
    if ($cat === null) { Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$t, 'Cat ' . uniqid()]); $cat = (int)Database::lastInsertId(); }
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, ?, ?, 'pcs')", [$t, $cat, $name, $cost, $price]);
    $p = (int)Database::lastInsertId();
    if ($qty > 0) { Database::beginTransaction(); InventoryModel::postMovement($p, $qty, 'adjustment', null, 'stock', $t); Database::commit(); }
    return $p;
}
function onHand(int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]); }
function sell(int $p, float $q): array { return SaleModel::create(date('Y-m-d'), [['product_id' => $p, 'quantity' => $q, 'unit_price' => 30000]]); }
function day(int $t, string $d): ?array { return Database::fetchOne('SELECT status, closed_at FROM business_days WHERE tenant_id = ? AND `date` = ?', [$t, $d]); }
function closeRec(int $t, int $p, string $d): ?array { return Database::fetchOne('SELECT physical_quantity, expected_quantity, variance, notes FROM closing_stock_records WHERE tenant_id = ? AND product_id = ? AND record_date = ?', [$t, $p, $d]); }
function openDay(int $t, string $d): void { Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', ?)", [$t, $d, $d . ' 08:00:00']); }
function moveAt(int $t, int $p, float $q, string $at): void {
    Database::beginTransaction(); InventoryModel::postMovement($p, $q, 'adjustment', null, 'dated', $t); Database::commit();
    Database::query('UPDATE stock_movements SET created_at = ? WHERE id = (SELECT id FROM (SELECT MAX(id) id FROM stock_movements WHERE product_id = ?) x)', [$at, $p]);
}
function movesOf(int $t): int { return (int)Database::fetchValue('SELECT COUNT(*) FROM stock_movements WHERE tenant_id = ?', [$t]); }
function httpH(int $port, string $method, string $path, string $jar, $post = [], array $headers = []): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => $headers];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = is_array($post) && !array_filter($post, fn($v) => $v instanceof CURLFile) ? http_build_query($post) : $post; }
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    $head = substr($raw, 0, $hs);
    return ['status' => $st, 'head' => $head, 'body' => substr($raw, $hs), 'json' => json_decode(substr($raw, $hs), true), 'location' => preg_match('/^Location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : ''];
}
$J = ['Accept: application/json'];
$today = date('Y-m-d'); $yesterday = date('Y-m-d', strtotime('-1 day')); $tomorrow = date('Y-m-d', strtotime('+1 day'));
$D = date('Y-m-d', strtotime('-37 days'));

echo "\n=== A1: a stale open day (10 Oct) and a sale today (16 Nov) ===\n";
[$A, $uA] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $A;
$P = item($A, 'Auto item', 10);
Database::query('UPDATE stock_movements SET created_at = ? WHERE tenant_id = ?', [date('Y-m-d 09:00:00', strtotime($D . ' -1 day')), $A]);
openDay($A, $D);
moveAt($A, $P, -2, $D . ' 15:00:00');
moveAt($A, $P, 3, date('Y-m-d 10:00:00', strtotime($D . ' +2 days')));
$m0 = movesOf($A);
$s = sell($P, 1);
check('the sale is dated today, not the stale open day', $s['success'] && Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$s['sale_id']]) === $today, json_encode($s));
check('the stale day closed as of 23:59:59 that day', day($A, $D) === ['status' => 'closed', 'closed_at' => $D . ' 23:59:59'], json_encode(day($A, $D)));
$rec = closeRec($A, $P, $D);
check('its close is "not counted" with expected = ledger at day end (8)', $rec && $rec['physical_quantity'] === null && $rec['variance'] === null && (float)$rec['expected_quantity'] === 8.0, json_encode($rec));
$exp = null; foreach (ClosingStockModel::getForDate($D, $A) as $r) if ((int)$r['product_id'] === $P) $exp = (float)$r['expected_qty'];
check('the close screen for that day shows the same 8', $exp === 8.0, (string)$exp);
check('today opened by itself and is the only open day', day($A, $today)['status'] === 'open' && (int)Database::fetchValue("SELECT COUNT(*) FROM business_days WHERE tenant_id = ? AND status = 'open'", [$A]) === 1);
check('the day close did not touch stock (only the sale moved it)', onHand($P) === 10.0 && movesOf($A) === $m0 + 1, onHand($P) . ' / ' . (movesOf($A) - $m0));
check('policy: automatic is not manual and always allows sales', !ReconPolicy::isManual($A) && ReconPolicy::salesAllowed($A) && ReconPolicy::mode($A) === 'auto');
check('the business date is today', Day::businessDate($A, $today) === $today);
Day::rollover($A, $tomorrow);
check('a run after midnight closes today as of 23:59:59 and opens tomorrow', day($A, $today) === ['status' => 'closed', 'closed_at' => $today . ' 23:59:59'] && day($A, $tomorrow)['status'] === 'open');
$late = sell($P, 1);
check('a sale started before midnight does not reopen the closed day', day($A, $today)['status'] === 'closed', 'today is ' . day($A, $today)['status'] . ', sale ' . json_encode($late));

echo "\n=== A2: several stale days at once; another business untouched ===\n";
[$B] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $B;
$Q = item($B, 'Multi', 20);
$Q2 = item($B, 'Never moved', 4);
$days = [date('Y-m-d', strtotime('-9 days')), date('Y-m-d', strtotime('-6 days')), date('Y-m-d', strtotime('-2 days'))];
Database::query('UPDATE stock_movements SET created_at = ? WHERE tenant_id = ?', [date('Y-m-d 07:00:00', strtotime('-10 days')), $B]);
foreach ($days as $i => $d) { openDay($B, $d); moveAt($B, $Q, -($i + 1), $d . ' 12:00:00'); }
[$Bx] = biz('smb', 'auto');
openDay($Bx, $days[0]);
[$By] = biz('smb', 'daily');
openDay($By, $days[0]);
$inv0 = [onHand($Q), onHand($Q2)]; $m0 = movesOf($B);
Day::rollover($B, $today);
$exp = array_map(fn($d) => (float)closeRec($B, $Q, $d)['expected_quantity'], $days);
check('every stale day closed with its own day-end ledger (19, 17, 14)', $exp === [19.0, 17.0, 14.0] && array_filter($days, fn($d) => day($B, $d)['status'] !== 'closed') === [], json_encode($exp));
check('a product with no move in those days carries its balance (4)', array_map(fn($d) => (float)closeRec($B, $Q2, $d)['expected_quantity'], $days) === [4.0, 4.0, 4.0]);
check('stock and the movement ledger are unchanged by the rollover', [onHand($Q), onHand($Q2)] === $inv0 && movesOf($B) === $m0);
check('today is open for B', day($B, $today)['status'] === 'open');
check("another automatic business's stale day is untouched", day($Bx, $days[0])['status'] === 'open' && !day($Bx, $today));
check('a manual business is never rolled over', Day::rollover($By, $today) === null && day($By, $days[0])['status'] === 'open' && !day($By, $today));
$_SESSION['tenant_id'] = $By;
$sb = sell(item($By, 'Manual item', 5), 1);
check('manual mode still dates a sale to its open day, as before', $sb['success'] && Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$sb['sale_id']]) === $days[0]);

echo "\n=== A3: concurrent first requests of the day ===\n";
[$C] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $C;
$cp = [];
for ($i = 0; $i < 4; $i++) $cp[] = item($C, "Conc {$i}", 50);
Database::query('UPDATE stock_movements SET created_at = ? WHERE tenant_id = ?', [date('Y-m-d 07:00:00', strtotime('-5 days')), $C]);
foreach ([-4, -3, -2] as $k) openDay($C, date('Y-m-d', strtotime("{$k} days")));
$at = microtime(true) + 2.5; $procs = [];
for ($i = 0; $i < 10; $i++) {
    $kind = $i % 2 ? 'sale' : 'roll';
    $procs[] = proc_open([PHP_BINARY, __FILE__, 'worker', $kind, (string)$C, (string)$cp[$i % 4], (string)$at], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pp);
    $pipes[] = $pp[1];
}
$outs = [];
foreach ($procs as $i => $p) { $outs[] = trim(stream_get_contents($pipes[$i])); proc_close($p); }
check('all 10 workers finished without an error', count(array_filter($outs, fn($o) => str_ends_with($o, 'ok'))) === 10, json_encode(array_values(array_filter($outs, fn($o) => !str_ends_with($o, 'ok')))));
check('each stale day closed once, one record per product', (int)Database::fetchValue("SELECT COUNT(*) FROM business_days WHERE tenant_id = ? AND `date` < ? AND status = 'closed'", [$C, $today]) === 3
    && (int)Database::fetchValue('SELECT COUNT(*) FROM closing_stock_records WHERE tenant_id = ?', [$C]) === 12);
check('exactly one open day, today', Database::fetchAll("SELECT `date` FROM business_days WHERE tenant_id = ? AND status = 'open'", [$C]) === [['date' => $today]]);
check('all 5 sales are dated today and stock fell by 5', (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ? AND sale_date = ?', [$C, $today]) === 5
    && array_sum(array_map('onHand', $cp)) === 195.0, (string)array_sum(array_map('onHand', $cp)));

echo "\n=== A4: switching modes ===\n";
[$G] = biz('smb', 'daily'); $_SESSION['tenant_id'] = $G;
$PG = item($G, 'Switch item', 10);
openDay($G, $D);
$s1 = sell($PG, 1);
Database::query("UPDATE tenants SET operating_mode = 'auto' WHERE id = ?", [$G]);
$s2 = sell($PG, 1);
check('daily then auto: the next sale is today and the stale day closes', Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$s1['sale_id']]) === $D
    && Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$s2['sale_id']]) === $today && day($G, $D)['status'] === 'closed');
[$H] = biz('smb', 'daily'); $_SESSION['tenant_id'] = $H;
$PH = item($H, 'Counted item', 10);
Day::open($H, $today);
sell($PH, 1);
Day::close($H, $today, [$PH => '7']);
$r0 = closeRec($H, $PH, $today);
Database::query("UPDATE tenants SET operating_mode = 'auto' WHERE id = ?", [$H]);
$s3 = sell($PH, 1);
check('a manually closed today takes sales again once automatic', $s3['success'] && day($H, $today)['status'] === 'open', json_encode($s3));
Day::rollover($H, $tomorrow);
$r1 = closeRec($H, $PH, $today);
check('the manual count survives the automatic close (physical 7)', (float)$r1['physical_quantity'] === 7.0, json_encode($r1));
check('...and its variance still equals physical minus expected', abs((float)$r1['variance'] - ((float)$r1['physical_quantity'] - (float)$r1['expected_quantity'])) < 0.0001,
    'before ' . json_encode($r0) . ' after ' . json_encode($r1));
[$I] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $I;
$PI = item($I, 'Back to manual', 10);
sell($PI, 1);
Database::query("UPDATE tenants SET operating_mode = 'daily' WHERE id = ?", [$I]);
check('auto then manual: today stays open and can be closed by hand', sell($PI, 1)['success'] && Day::close($I, $today) === ['counted' => 0, 'not_counted' => 1]);
$s4 = sell($PI, 1);
check('...after which manual mode refuses sales again', !$s4['success'] && str_contains($s4['error'], 'No active business day'));
[$K] = biz('enterprise', 'auto'); $_SESSION['tenant_id'] = $K;
$PK = item($K, 'Cont item', 10);
openDay($K, $D);
Database::query("UPDATE tenants SET operating_mode = 'continuous' WHERE id = ?", [$K]);
$s5 = sell($PK, 1);
check('continuous (Enterprise) dates today and leaves days alone, as before', $s5['success'] && Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$s5['sale_id']]) === $today && day($K, $D)['status'] === 'open');
$col = Database::fetchOne("SELECT column_default, column_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'tenants' AND column_name = 'operating_mode'");
check('migration 052: auto is the column default and a valid value', str_contains((string)$col['column_default'], 'auto') && str_contains((string)$col['column_type'], "'auto'"), json_encode($col));
foreach (['auto' => 'auto', 'daily' => 'daily', 'junk' => 'continuous'] as $pick => $want) {
    [$U] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $U;
    Database::query('UPDATE tenants SET tier = ? WHERE id = ?', ['smb', $U]);
    UpgradeModel::saveStage('scaffold', ['scaffold' => ['main_location_name' => 'HQ', 'operating_mode' => $pick]], $U);
    $cr = UpgradeModel::commit($U);
    check("upgrade wizard: '{$pick}' commits as {$want}", $cr['success'] && Database::fetchValue('SELECT operating_mode FROM tenants WHERE id = ?', [$U]) === $want, json_encode($cr));
}

echo "\n=== A5: voids and refunds in automatic mode ===\n";
[$V, $uV] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $V;
$PV = item($V, 'Void item', 10);
$sv = sell($PV, 2);
check("today's sale can be voided", SaleModel::void((int)$sv['sale_id'])['success'] && onHand($PV) === 10.0);
$se = sell($PV, 3);
Database::query('UPDATE sales SET sale_date = ? WHERE id = ?', [$yesterday, $se['sale_id']]);
Database::query("UPDATE business_days SET `date` = ?, status = 'closed', closed_at = ? WHERE tenant_id = ? AND `date` = ?", [$yesterday, $yesterday . ' 23:59:59', $V, $today]);
$vr = SaleModel::void((int)$se['sale_id']);
check("an earlier day's sale cannot be voided, and says to refund", !$vr['success'] && str_contains($vr['error'], 'Refund it instead') && onHand($PV) === 7.0, json_encode($vr));
$siid = (int)Database::fetchValue('SELECT id FROM sale_items WHERE sale_id = ?', [$se['sale_id']]);
$rr = ReturnModel::create((int)$se['sale_id'], [['sale_item_id' => $siid, 'quantity' => 1]], 'cash', 'auto refund', $V);
$ret = $rr['success'] ? Database::fetchOne('SELECT return_date FROM `returns` WHERE id = ?', [$rr['return_id']]) : null;
check('the refund is recorded today and restocks', $rr['success'] && $ret['return_date'] === $today && onHand($PV) === 8.0, json_encode($rr));
check('the refund opened today by itself', day($V, $today)['status'] === 'open');
$led = Database::fetchAll("SELECT DISTINCT ledger_date FROM financial_ledger WHERE tenant_id = ? AND reference_type = 'return'", [$V]);
check("the refund's money is dated today", $led === [['ledger_date' => $today]], json_encode($led));
$_SESSION['tenant_id'] = $By;
$sd = Database::fetchValue('SELECT id FROM sales WHERE tenant_id = ? ORDER BY id DESC LIMIT 1', [$By]);
Database::query("UPDATE business_days SET status = 'closed' WHERE tenant_id = ?", [$By]);
openDay($By, $today);
check('manual mode keeps its old void message', (SaleModel::void((int)$sd)['error'] ?? '') === 'Sales can only be voided on the same day.');

echo "\n=== A6: day pages, header and the cron script over HTTP ===\n";
[$proc, $port] = startTestServer();
[$W, $uW] = biz('smb', 'auto'); $_SESSION['tenant_id'] = $W;
$PW = item($W, 'Web item', 5);
openDay($W, $D);
$jw = login($port, $uW['Owner']);
$home = http($port, 'GET', '/index.php', $jw);
check('the first page view closes the stale day and opens today', $home['status'] === 200 && day($W, $D)['status'] === 'closed' && day($W, $today)['status'] === 'open');
check('the header has no Open Day or Close Day button in automatic mode', !str_contains($home['body'], 'aria-label="Close day"') && !str_contains($home['body'], 'aria-label="Open day"'));
foreach (['/closing_stock.php?gate=1&date=' . $today, '/opening_stock.php?gate=1'] as $u) {
    $r = http($port, 'GET', $u, $jw);
    check("{$u} sends an automatic business to Count stock", $r['status'] === 302 && str_contains($r['location'], 'cycle_count.php'), $r['status'] . ' ' . $r['location']);
}
$r = http($port, 'POST', '/closing_stock.php', $jw, ['csrf_token' => token($home['body']), 'action' => 'close', 'record_date' => $today, 'physical_qty' => [$PW => '1']]);
check('a close posted by hand is refused and changes nothing', $r['status'] === 302 && day($W, $today)['status'] === 'open' && onHand($PW) === 5.0);
$jm = login($port, $users = roleBusiness('smb')[1]['Owner']);
check('a manual business still gets the close screen', http($port, 'GET', '/opening_stock.php?gate=1', $jm)['status'] === 200);
[$N, $uN] = biz('smb', 'daily'); $_SESSION['tenant_id'] = $N;
$PN1 = item($N, 'Note kept', 5); $PN2 = item($N, 'Count changed', 5);
$jn = login($port, $uN['Owner']);
$og = http($port, 'GET', '/opening_stock.php?gate=1', $jn);
$r = http($port, 'POST', '/opening_stock.php', $jn, ['csrf_token' => token($og['body']), 'qty' => [$PN1 => '5', $PN2 => '3'],
    'notes' => [$PN1 => 'shelf A', $PN2 => ''], 'reason' => [$PN1 => 'Unrecorded Sale', $PN2 => 'Counting Error'], 'custom_note' => [$PN1 => 'ignored', $PN2 => 'two missing']]);
$on = fn($p) => Database::fetchValue('SELECT notes FROM opening_stock_records WHERE tenant_id = ? AND product_id = ? AND record_date = ?', [$N, $p, $today]);
check('an opening note is saved, with no reason when the count matches', $r['status'] === 302 && $on($PN1) === 'shelf A', var_export($on($PN1), true));
check('a changed opening count keeps its reason and explanation', $on($PN2) === '[Counting Error] two missing', var_export($on($PN2), true));
$firstSale = (int)sell($PN1, 0.01)['sale_id'];
for ($i = 0; $i < ITEMS_PER_PAGE; $i++) sell($PN1, 0.01);
$ids = fn($p) => preg_match_all('/sale_id=(\d+)/', http($port, 'GET', '/returns.php?action=new&page=' . $p, $jn)['body'], $m) ? array_unique($m[1]) : [];
[$pg1, $pg2] = [$ids(1), $ids(2)];
check('the return sale picker moves to page 2', $firstSale > 0 && count($pg1) === ITEMS_PER_PAGE && count($pg2) === 1 && !array_intersect($pg1, $pg2), count($pg1) . ' then ' . count($pg2));
$bad = [];
foreach (['/inventory.php', '/movements.php', '/returns.php', '/returns.php?action=new&', '/sales.php', '/reports.php', '/expenses.php', '/settings'] as $u) {
    $r = http($port, 'GET', $u . (str_contains($u, '?') ? '' : '?') . 'search[]=a&cat[]=b&page[]=2&sort[]=x&dir[]=y&from[]=1&to[]=2&type[]=z&report[]=q&s[]=w', $jn);
    if ($r['status'] >= 500) $bad[] = $u . ' ' . $r['status'];
}
check('list values in a web address never cause an error page', !$bad, implode(', ', $bad));
$sp = http($port, 'GET', '/settings', $jw);
check('settings names the modes in plain words', str_contains($sp['body'], 'Automatic: opens and closes at midnight') && str_contains($sp['body'], 'Manual: you open and close each day'));
$r = http($port, 'POST', '/settings', $jw, ['csrf_token' => token($sp['body']), 'day__mode' => 'daily', 'cash__variance_threshold' => '0']);
$m1 = Database::fetchValue('SELECT operating_mode FROM tenants WHERE id = ?', [$W]);
$r2 = http($port, 'POST', '/settings', $jw, ['csrf_token' => token($sp['body']), 'day__mode' => 'auto', 'cash__variance_threshold' => '0']);
$r3 = http($port, 'POST', '/settings', $jw, ['csrf_token' => token($sp['body']), 'day__mode' => 'nightly', 'cash__variance_threshold' => '0']);
check('a shop owner switches manual and automatic in settings; junk is refused', $m1 === 'daily' && $r3['status'] === 422 && Database::fetchValue('SELECT operating_mode FROM tenants WHERE id = ?', [$W]) === 'auto', "{$r['status']} {$r2['status']} {$r3['status']}");
[$E, $uE] = biz('enterprise', 'auto');
$je = login($port, $uE['Owner']);
$cu = http($port, 'GET', '/cash_up.php', $je);
$picked = preg_match('/name="operating_mode" value="(\w+)" checked/', $cu['body'], $mm) ? $mm[1] : '';
http($port, 'POST', '/cash_up.php', $je, ['csrf_token' => token($cu['body']), 'action' => 'save_settings', 'operating_mode' => $picked, 'cash_variance_threshold' => '500', 'period_lock_date' => '']);
check('saving the cash-up settings keeps automatic mode', Database::fetchValue('SELECT operating_mode FROM tenants WHERE id = ?', [$E]) === 'auto',
    "form pre-selects '{$picked}', mode is now " . Database::fetchValue('SELECT operating_mode FROM tenants WHERE id = ?', [$E]));
$_SESSION['tenant_id'] = $W; $sv2 = sell($PW, 1);
Database::query('UPDATE sales SET sale_date = ? WHERE id = ?', [$yesterday, $sv2['sale_id']]);
$sv3 = sell($PW, 1);
$vOld = http($port, 'GET', "/sales.php?action=view&id={$sv2['sale_id']}", $jw)['body'];
$vNew = http($port, 'GET', "/sales.php?action=view&id={$sv3['sale_id']}", $jw)['body'];
check('the sale page offers Void only for a sale of today', str_contains($vNew, 'value="void"') && !str_contains($vOld, 'value="void"'));
[$X] = biz('smb', 'auto'); openDay($X, $D); [$Xd] = biz('smb', 'daily'); openDay($Xd, $D);
$cron = fn() => run_cron();
function run_cron(): array {
    $p = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/_integration_prepend.php', __DIR__ . '/../tools/day_rollover.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pp);
    $o = stream_get_contents($pp[1]);
    return [proc_close($p), $o];
}
$snap = fn() => Database::fetchAll('SELECT tenant_id, `date`, status, closed_at FROM business_days WHERE tenant_id IN (?, ?) ORDER BY tenant_id, `date`', [$X, $Xd]);
[$c1, $o1] = $cron();
$after1 = $snap(); $recs1 = (int)Database::fetchValue('SELECT COUNT(*) FROM closing_stock_records WHERE tenant_id = ?', [$X]);
check('the cron script closes the stale day and opens today', $c1 === 0 && day($X, $D)['status'] === 'closed' && day($X, $today)['status'] === 'open' && str_contains($o1, 'Days rolled over'), trim((string)strrchr("\n" . trim($o1), "\n")));
check('...and leaves a manual business alone', day($Xd, $D)['status'] === 'open' && !day($Xd, $today));
[$c2, $o2] = $cron();
check('running it twice changes nothing', $c2 === 0 && $snap() === $after1 && (int)Database::fetchValue('SELECT COUNT(*) FROM closing_stock_records WHERE tenant_id = ?', [$X]) === $recs1);

echo "\n=== B1: the stock-count modal ===\n";
[$N, $uN] = biz('enterprise', 'auto'); $_SESSION['tenant_id'] = $N;
[$N2, $uN2] = biz('enterprise', 'auto');
$PN = item($N, 'Count me', 6);
$PO = item($N2, 'Not yours', 9);
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Branch N', 0, 1)", [$N]); $brN = (int)Database::lastInsertId();
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Branch O', 0, 1)", [$N2]); $brO = (int)Database::lastInsertId();
$mainN = (int)Database::fetchValue('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1', [$N]);
Database::beginTransaction(); InventoryModel::postMovement($PN, 4, 'adjustment', null, 'branch', $N, $brN); Database::commit();
$jn = login($port, $uN['Owner']);
$oh = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$PO}&loc=", $jn, [], $J);
check("another business's product reads as 0, not its stock", ($oh['json']['qty'] ?? null) === '0', $oh['body']);
$oh = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$PN}&loc={$brO}", $jn, [], $J);
check("another business's location is refused", $oh['status'] === 422 && ($oh['json']['ok'] ?? null) === false, $oh['status'] . ' ' . $oh['body']);
$cashId = (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$uN['Cashier']]);
Database::query('INSERT INTO user_locations (tenant_id, user_id, location_id) VALUES (?, ?, ?)', [$N, $cashId, $brN]);
$jnc = login($port, $uN['Cashier']);
$a = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$PN}&loc={$mainN}", $jnc, [], $J);
$b = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$PN}&loc={$brN}", $jnc, [], $J);
check('a branch-only user reads their branch but not Main', $a['status'] === 422 && ($b['json']['qty'] ?? '') === '4', $a['status'] . ' ' . $b['body']);
$fail = ''; try { Ims\Modules\Stock\Stock::countIfUnchanged($N, $PN, '1', '10', 'x'); } catch (LogicException $e) { $fail = $e->getMessage(); }
check('a count outside a transaction is refused', str_contains($fail, 'transaction'));
$tokN = token(http($port, 'GET', '/inventory.php', $jn)['body']);
http($port, 'POST', '/inventory.php', $jn, ['csrf_token' => $tokN, 'product_id' => $PN, 'location_id' => $brO, 'count' => '0', 'seen' => '0', 'note' => 'x']);
check("a count at another business's branch changes nothing", onHand($PN) === 10.0 && LocationModel::productQtyAt($PN, $brN, $N) == 4);

echo "\n=== C1: logo upload ===\n";
$tmp = sys_get_temp_dir() . '/owner2_' . uniqid();
@mkdir($tmp);
$img = function (string $name, int $w, int $h, string $type = 'png') use ($tmp): string {
    $im = imagecreatetruecolor($w, $h); imagefill($im, 0, 0, imagecolorallocate($im, 20, 120, 200));
    $f = "{$tmp}/{$name}";
    match ($type) { 'png' => imagepng($im, $f), 'jpg' => imagejpeg($im, $f), 'webp' => imagewebp($im, $f), 'gif' => imagegif($im, $f) };
    return $f;
};
// A tiny 1-bit PNG with huge declared dimensions.
$bomb = function (int $w, int $h) use ($tmp): string {
    $chunk = fn($t, $d) => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    $z = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]); $row = "\0" . str_repeat("\0", (int)ceil($w / 8)); $idat = '';
    for ($y = 0; $y < $h; $y++) $idat .= deflate_add($z, $row, ZLIB_NO_FLUSH);
    $idat .= deflate_add($z, '', ZLIB_FINISH);
    $f = "{$tmp}/bomb.png";
    file_put_contents($f, "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $w, $h, 1, 0, 0, 0, 0)) . $chunk('IDAT', $idat) . $chunk('IEND', ''));
    return $f;
};
[$L, $uL] = biz('smb', 'auto');
[$L2, $uL2] = biz('smb', 'auto');
$jl = login($port, $uL['Owner']); $jl2 = login($port, $uL2['Owner']);
$stok = fn(string $jar) => token(http($port, 'GET', '/settings', $jar)['body']);
$brand = function (string $jar, array $f) use ($port, $stok) {
    $r = httpH($port, 'POST', '/settings/brand', $jar, $f + ['csrf_token' => $stok($jar)]);
    $page = http($port, 'GET', '/settings', $jar)['body'];
    return $r + ['flash' => preg_match('/data-bizz="(\w+)"[^>]*>([^<]*)</', $page, $m) ? [$m[1], html_entity_decode($m[2])] : null];
};
$logoOf = fn(int $t) => Branding::for($t)['logo'];
$up = fn(string $jar, string $file, string $mime = 'image/png', string $as = 'logo.png', array $more = []) => $brand($jar, $more + ['logo' => new CURLFile($file, $mime, $as), 'brand_color' => '#0E9F6E']);
$r = $up($jl, $img('big.png', 2000, 1000));
$l1 = $logoOf($L);
$sz = $l1 ? getimagesize(PUBLIC_PATH . '/' . $l1) : null;
check('a 2000x1000 PNG is saved as a 512x256 PNG for this business', $r['status'] === 303 && $l1 && str_starts_with($l1, "uploads/logos/logo_{$L}_") && $sz[0] === 512 && $sz[1] === 256 && $sz['mime'] === 'image/png', json_encode([$r['status'], $r['flash'], $l1, $sz]));
$r = $up($jl, $img('small.jpg', 100, 50, 'jpg'), 'image/jpeg', 'small.jpg');
$l2 = $logoOf($L);
check('a JPG is accepted, kept at its size, and the old file is removed', $l2 && $l2 !== $l1 && !is_file(PUBLIC_PATH . '/' . $l1) && getimagesize(PUBLIC_PATH . '/' . $l2)[0] === 100);
$r = $up($jl, $img('w.webp', 64, 64, 'webp'), 'image/webp', 'w.webp');
check('a WebP is accepted', $logoOf($L) !== $l2 && $r['flash'][0] === 'success', json_encode($r['flash']));
$cur = $logoOf($L);
$bad = [
    'a GIF' => [$img('a.gif', 64, 64, 'gif'), 'image/gif', 'a.gif'],
    'an SVG with a script' => [(function () use ($tmp) { file_put_contents("{$tmp}/s.svg", '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'); return "{$tmp}/s.svg"; })(), 'image/svg+xml', 's.svg'],
    'a PHP file renamed .png' => [(function () use ($tmp) { file_put_contents("{$tmp}/shell.png", '<?php echo "pwned"; ?>'); return "{$tmp}/shell.png"; })(), 'image/png', 'shell.png'],
    'a 10x10 image' => [$img('tiny.png', 10, 10), 'image/png', 'tiny.png'],
    'a 6001x20 image' => [$img('wide.png', 6001, 20), 'image/png', 'wide.png'],
    'an over-2 MB file' => [(function () use ($img) { $f = $img('fat.png', 64, 64); file_put_contents($f, str_repeat("\0", 2200000), FILE_APPEND); return $f; })(), 'image/png', 'fat.png'],
];
foreach ($bad as $what => [$f, $mime, $as]) {
    $r = $up($jl, $f, $mime, $as);
    check("{$what} is refused with a message and saves nothing", $r['status'] === 303 && ($r['flash'][0] ?? '') === 'error' && $logoOf($L) === $cur, json_encode([$r['status'], $r['flash']]));
}
$files0 = glob($logoDir . '/*');
$r = $up($jl, $bomb(30000, 30000));
check('a tiny PNG declaring 30000x30000 is refused cleanly, not a crash', $r['status'] === 303 && ($r['flash'][0] ?? '') === 'error' && glob($logoDir . '/*') === $files0, json_encode([$r['status'], $r['flash'], substr(strip_tags($r['body']), 0, 160)]));
$poly = $img('poly.png', 64, 64);
$raw = file_get_contents($poly);
$txt = 'Comment' . "\0" . '<?php system($_GET[1]); ?>';
$raw = substr($raw, 0, -12) . pack('N', strlen($txt)) . 'tEXt' . $txt . pack('N', crc32('tEXt' . $txt)) . substr($raw, -12) . '<?php echo 1; ?>';
file_put_contents($poly, $raw);
$r = $up($jl, $poly);
$lp = $logoOf($L);
check('a PNG carrying PHP is re-encoded: no PHP text survives', $lp !== $cur && !str_contains((string)file_get_contents(PUBLIC_PATH . '/' . $lp), '<?php') && str_ends_with($lp, '.png'), json_encode($r['flash']));
$r = $up($jl2, $img('b.png', 80, 80));
$lb = $logoOf($L2);
check("another business's upload is its own file and leaves this logo", $lb && str_contains($lb, "logo_{$L2}_") && $logoOf($L) === $lp && is_file(PUBLIC_PATH . '/' . $lp));
$r = $brand($jl2, ['remove_logo' => '1', 'brand_color' => '#0E9F6E']);
check("removing a logo removes only that business's", $logoOf($L2) === null && !is_file(PUBLIC_PATH . '/' . $lb) && is_file(PUBLIC_PATH . '/' . $lp));
$tc = token(http($port, 'GET', '/index.php', $jlc = login($port, $uL['Cashier']))['body']);
$r = httpH($port, 'POST', '/settings/brand', $jlc, ['csrf_token' => $tc, 'remove_logo' => '1']);
check('a Cashier cannot change branding (403)', $r['status'] === 403 && $logoOf($L) === $lp, (string)$r['status']);
$r = httpH($port, 'POST', '/settings/brand', $jl, ['remove_logo' => '1']);
check('no form token is refused (403)', $r['status'] === 403 && $logoOf($L) === $lp, (string)$r['status']);

echo "\n=== C2: colour and the BIZLQ mark ===\n";
$colorOf = fn(int $t) => Branding::for($t)['color'];
$r = $brand($jl, ['brand_color' => '#12ab9f']);
check('a colour is saved upper-case', $colorOf($L) === '#12AB9F' && $r['flash'][0] === 'success');
foreach (['#12345', 'red', '#0E9F6E;}body{display:none}', 'expression(alert(1))', ' #GGGGGG'] as $c) {
    $r = $brand($jl, ['brand_color' => $c]);
    check("a bad colour '{$c}' is refused and the old one kept", ($r['flash'][0] ?? '') === 'error' && $colorOf($L) === '#12AB9F', json_encode($r['flash']));
}
$r = httpH($port, 'POST', '/settings/brand', $jl, ['csrf_token' => $stok($jl), 'brand_color' => ['#000000']]);
check('a colour sent as a list is not a crash', $r['status'] < 500, (string)$r['status']);
$brand($jl, ['brand_color' => '#12AB9F']);
$r = $up($jl, $img('c.png', 40, 40), 'image/png', 'c.png', ['brand_color' => 'blue']);
check('a bad colour also stops the logo in the same save', $logoOf($L) === $lp);
$r = $brand($jl, ['brand_color' => '#12AB9F', 'brand_powered' => '0']);
check('a small shop cannot hide the BIZLQ mark', ($r['flash'][0] ?? '') === 'error' && Branding::for($L)['powered'] === true && !Database::fetchValue("SELECT 1 FROM tenant_settings WHERE tenant_id = ? AND `key` = 'brand.powered_by'", [$L]));
Branding::put($L, 'brand.powered_by', false);
check('even a stored "hide" is ignored for a small shop', Branding::for($L)['powered'] === true);
$sf = http($port, 'GET', '/settings', $jl)['body'];
check('the settings panel shows the mark switch disabled for a small shop', (bool)preg_match('/id="b_powered"[^>]*disabled/', $sf) && str_contains($sf, 'Enterprise can hide it.'));
[$M, $uM] = biz('enterprise', 'auto');
$jmo = login($port, $uM['Owner']);
$r = $brand($jmo, ['brand_color' => '#FFD400', 'brand_powered' => '0']);
check('Enterprise can hide the mark', Branding::for($M)['powered'] === false && $r['flash'][0] === 'success');
$r = $brand($jmo, ['brand_color' => '#FFD400', 'brand_powered' => '1']);
check('...and show it again', Branding::for($M)['powered'] === true);
Branding::put($M, 'brand.powered_by', false);
Database::query("UPDATE tenants SET tier = 'smb' WHERE id = ?", [$M]);
check('a business that leaves Enterprise shows the mark again', Branding::for($M)['powered'] === true);
Database::query("UPDATE tenants SET tier = 'enterprise' WHERE id = ?", [$M]);
$lumF = function (array $c): float { $f = fn($v) => ($v /= 255) <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4; return 0.2126 * $f($c[0]) + 0.7152 * $f($c[1]) + 0.0722 * $f($c[2]); };
$hexC = fn(string $h) => [hexdec(substr($h, 1, 2)), hexdec(substr($h, 3, 2)), hexdec(substr($h, 5, 2))];
$con = fn(string $a, string $b) => (max($lumF($hexC($a)), $lumF($hexC($b))) + 0.05) / (min($lumF($hexC($a)), $lumF($hexC($b))) + 0.05);
$weakStrong = []; $weakOn = [];
for ($i = 0; $i < 4096; $i++) {
    $c = sprintf('#%02X%02X%02X', ($i >> 8) * 17, (($i >> 4) & 15) * 17, ($i & 15) * 17);
    preg_match('/--primary-strong:(#\w+);.*--on-primary:(#\w+);/', Branding::css($c), $mm);
    if ($con($mm[1], '#FFFFFF') < 4.5) $weakStrong[] = $c;
    if ($con($mm[2], $c) < max($con('#FFFFFF', $c), $con('#111111', $c)) - 0.001 && $con($mm[2], $c) < 4.5) $weakOn[] = $c;
}
check('the strong brand shade always reads on white (4.5:1), all 4096 colours', !$weakStrong, implode(' ', array_slice($weakStrong, 0, 6)));
check('text on the brand colour is the more readable choice whenever it is under 4.5:1', !$weakOn, count($weakOn) . ' colours, e.g. ' . implode(' ', array_slice($weakOn, 0, 6)) . ' (#FF0000 white ' . round($con('#FFFFFF', '#FF0000'), 2) . ' vs #111 ' . round($con('#111111', '#FF0000'), 2) . ')');
check('css() refuses anything that is not #RRGGBB', Branding::css('#fff') === '' && Branding::css('red;}x{') === '' && Branding::css(null) === '');

echo "\n=== C3: brand stylesheet ===\n";
$anon = tempnam(sys_get_temp_dir(), 'jar');
$css = httpH($port, 'GET', "/brand_css.php?b={$L}", $jl);
check('brand_css serves the colour as CSS with nosniff', $css['status'] === 200 && str_starts_with($css['body'], ':root{--primary:#12AB9F;') && stripos($css['head'], 'text/css') !== false && stripos($css['head'], 'nosniff') !== false, $css['body']);
foreach (['abc', '0', '-5', '1e99', '99999999999999999999', "1' OR '1'='1", '<script>', "{$L}abc"] as $junk) {
    $r = httpH($port, 'GET', '/brand_css.php?b=' . rawurlencode($junk), $anon);
    $okBody = $r['body'] === '' || ($junk === "{$L}abc" && str_starts_with($r['body'], ':root{'));
    check("brand_css with b=" . substr($junk, 0, 20) . ' is plain CSS, no error text', $r['status'] === 200 && $okBody && !preg_match('/Warning|Fatal|Notice|<|Exception/', $r['body']), $r['status'] . ' ' . substr($r['body'], 0, 80));
}
$r = httpH($port, 'GET', '/brand_css.php?b[]=1', $anon);
check('brand_css with an array id is not an error', $r['status'] === 200 && !preg_match('/Warning|Fatal|<br/', $r['body']), substr($r['body'], 0, 80));
$r = httpH($port, 'GET', '/brand_css.php', $anon);
check('brand_css with no id is empty', $r['status'] === 200 && $r['body'] === '');

echo "\n=== C4: the public order page ===\n";
$slug = 'own2-' . substr(uniqid(), -6); $slugM = 'own2m-' . substr(uniqid(), -6);
Database::query('UPDATE tenants SET order_slug = ?, orders_enabled = 1 WHERE id = ?', [$slug, $L]);
Database::query('UPDATE tenants SET order_slug = ?, orders_enabled = 1 WHERE id = ?', [$slugM, $M]);
item($L, 'Order item', 5); item($M, 'Order item M', 5);
$op = http($port, 'GET', "/o/{$slug}", $anon)['body'];
check('the order page shows the logo, the brand colour and the mark', preg_match('#class="o-logo" src="[^"]*/' . preg_quote($lp, '#') . '"#', $op) === 1 && str_contains($op, "brand_css.php?b={$L}&amp;v=") && str_contains($op, 'Powered by <strong>BIZLQ</strong>'));
$brand($jmo, ['brand_color' => '#FFD400', 'brand_powered' => '0']);
$opm = http($port, 'GET', "/o/{$slugM}", $anon)['body'];
check('an Enterprise page with the mark hidden has no Powered by', !str_contains($opm, 'Powered by') && str_contains($opm, "brand_css.php?b={$M}"));

echo "\n=== D1: sale search ===\n";
[$S, $uS] = biz('enterprise', 'auto'); $_SESSION['tenant_id'] = $S;
[$S2, $uS2] = biz('enterprise', 'auto');
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$S, 'Grains']); $catS = (int)Database::lastInsertId();
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$S2, 'Theirs']); $catS2 = (int)Database::lastInsertId();
$pct = item($S, 'Rice 50% off', 5, 30000, 12000, $catS);
$und = item($S, 'Rice_bag', 5, 30000, 12000, $catS);
$pln = item($S, 'Plain rice', 5, 30000, 12000, $catS);
$bs = item($S, 'Back\\slash', 5, 30000, 12000, $catS);
$del = item($S, 'Rice deleted', 5, 30000, 12000, $catS);
Database::query('UPDATE products SET is_deleted = 1 WHERE id = ?', [$del]);
Database::query("UPDATE products SET sku = 'SKU-77' WHERE id = ?", [$pln]);
$for = item($S2, 'Rice foreign', 5, 30000, 12000, $catS2);
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Branch S', 0, 1)", [$S]); $brS = (int)Database::lastInsertId();
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Branch T', 0, 1)", [$S2]); $brT = (int)Database::lastInsertId();
$mainS = (int)Database::fetchValue('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1', [$S]);
Database::beginTransaction(); InventoryModel::postMovement($pln, 3, 'adjustment', null, 'branch', $S, $brS); Database::commit();
$jo = login($port, $uS['Owner']); $jc = login($port, $uS['Cashier']); $ja = login($port, $uS['Accountant']);
$find = fn(string $jar, string $qs) => httpH($port, 'GET', '/sales.php?ajax=search&' . $qs, $jar, [], $J);
$names = fn(array $r) => array_column($r['json']['items'] ?? [], 'name');
check('"%" finds only the name with a percent sign', $names($find($jo, 'q=' . rawurlencode('%'))) === ['Rice 50% off'], json_encode($names($find($jo, 'q=%25'))));
check('"_" finds only the name with an underscore', $names($find($jo, 'q=_')) === ['Rice_bag']);
check('a backslash is matched literally', $names($find($jo, 'q=' . rawurlencode('\\'))) === ['Back\\slash']);
foreach (["' OR 1=1 -- ", '") OR ("1"="1', "%' UNION SELECT 1,2,3 -- "] as $inj) {
    $r = $find($jo, 'q=' . rawurlencode($inj));
    check('injection text "' . substr($inj, 0, 12) . '" finds nothing and is not an error', $r['status'] === 200 && ($r['json']['items'] ?? null) === [], $r['status'] . ' ' . substr($r['body'], 0, 80));
}
$rice = $names($find($jo, 'q=rice'));
check('a word search skips deleted and other businesses, starts-with first', $rice === ['Rice 50% off', 'Rice_bag', 'Plain rice'], json_encode($rice));
check('an exact SKU finds the product', $names($find($jo, 'q=SKU-77')) === ['Plain rice']);
$r = $find($jo, 'q[]=x&cat[]=1');
check('list parameters do not break the search', $r['status'] === 200 && is_array($r['json']['items'] ?? null), $r['status'] . ' ' . substr($r['body'], 0, 80));
check("another business's category gives nothing", $find($jo, "cat={$catS2}")['json']['items'] === []);
$costs = fn(array $r) => array_unique(array_column($r['json']['items'] ?? [], 'cost'));
check('a Cashier never sees cost (search)', $costs($find($jc, 'q=rice')) === [0]);
$it = httpH($port, 'GET', "/sales.php?ajax=items&ids={$pln},{$pct}", $jc, [], $J);
check('a Cashier never sees cost (items)', array_unique(array_column($it['json']['items'] ?? [], 'cost')) === [0] && count($it['json']['items']) === 2);
$pr = httpH($port, 'GET', "/sales.php?ajax=product&pid={$pln}", $jc, [], $J);
check('a Cashier never sees cost (product)', is_array($pr['json']) && array_key_exists('cost_price', $pr['json']) && $pr['json']['cost_price'] === null);
check('the Owner and the Accountant do see cost', $costs($find($jo, 'q=rice')) === [12000] && $costs($find($ja, 'q=rice')) === [12000]);
$ns = http($port, 'GET', '/sales.php?action=new', $jc)['body'];
check('the Cashier sale screen says no money view', !str_contains($ns, '&quot;money&quot;:true') && !str_contains($ns, '&quot;cost&quot;') );
$it = httpH($port, 'GET', "/sales.php?ajax=items&ids={$for},{$del},{$pln},abc,-1,0,,99999999", $jo, [], $J);
check("ajax=items drops other businesses', deleted and junk ids", array_column($it['json']['items'] ?? [], 'id') === [$pln], $it['body']);
$it = httpH($port, 'GET', "/sales.php?ajax=items&ids[]={$pln}", $jo, [], $J);
check('ajax=items with a list parameter answers JSON, no warning', $it['status'] < 500 && is_array($it['json']) && !str_contains($it['body'], 'Warning'), $it['status'] . ' ' . substr($it['body'], 0, 120));
$r = $find($jo, "q=plain&loc={$brT}");
check("another business's location is refused", in_array($r['status'], [403, 422], true) && ($r['json']['items'] ?? null) === [], $r['status'] . ' ' . $r['body']);
check('a branch shows its own stock (Plain rice: Branch 3)', ($find($jo, "q=plain&loc={$brS}")['json']['items'][0]['qty'] ?? null) == 3 && ($find($jo, "q=plain&loc={$mainS}")['json']['items'][0]['qty'] ?? null) == 5);
$cashS = (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$uS['Cashier']]);
Database::query('INSERT INTO user_locations (tenant_id, user_id, location_id) VALUES (?, ?, ?)', [$S, $cashS, $brS]);
$jc = login($port, $uS['Cashier']);
$r = $find($jc, "q=plain&loc={$mainS}");
check('a branch-only Cashier cannot search Main', $r['status'] === 403 && ($r['json']['items'] ?? null) === [], (string)$r['status']);
check('...but can search their branch', ($find($jc, "q=plain&loc={$brS}")['json']['items'][0]['qty'] ?? null) == 3);
$ns = http($port, 'GET', '/sales.php?action=new', $jc)['body'];
check('the branch-only Cashier sale screen offers only their branch', str_contains($ns, 'id="sale-location"') && preg_match('#id="sale-location".*?</select>#s', $ns, $sel) && str_contains($sel[0], "value=\"{$brS}\"") && !str_contains($sel[0], "value=\"{$mainS}\""));
Database::query('DELETE FROM user_locations WHERE user_id = ?', [$cashS]);
[$Sm, $uSm] = biz('smb', 'auto');
$pSm = item($Sm, 'Smb rice', 5);
$r = $find(login($port, $uSm['Owner']), "q=smb&loc={$brS}");
check('a small shop ignores a location id in the search', $r['status'] === 200 && ($r['json']['items'][0]['qty'] ?? null) == 5, $r['body']);

echo "\n=== D2: the sale screen's totals match the server ===\n";
Database::query("INSERT INTO tax_classes (tenant_id, name, rate, kind, is_default, is_active) VALUES (?, 'VAT', 7.50, 'standard', 0, 1)", [$S]); $vat = (int)Database::lastInsertId();
$tp1 = item($S, 'Tax one', 500, 123456, 50000, $catS);
$tp2 = item($S, 'Tax free', 500, 99999, 40000, $catS);
$tp3 = item($S, 'Tax carton', 5000, 33333, 11111, $catS);
Database::query('UPDATE products SET tax_class_id = ? WHERE id IN (?, ?)', [$vat, $tp1, $tp3]);
Database::query("INSERT INTO product_uoms (tenant_id, product_id, name, factor) VALUES (?, ?, 'Carton', 12)", [$S, $tp3]); $uom = (int)Database::lastInsertId();
$its = httpH($port, 'GET', "/sales.php?ajax=items&ids={$tp1},{$tp2},{$tp3}", $jo, [], $J)['json']['items'];
usort($its, fn($a, $b) => $a['id'] <=> $b['id']);
$cfgFor = fn(bool $incl, bool $money = true) => ['search' => '/sales.php?ajax=search', 'scan' => null, 'tax' => true, 'uom' => true, 'money' => $money, 'vatInclusive' => $incl, 'cust' => true];
$scen = [
    ['id' => 'ex', 'incl' => false, 'od' => '50.01', 'actions' => [['pick', 0], ['pick', 0], ['pick', 0], ['pick', 1], ['qty', 1, '1.5'], ['disc', 0, '100'], ['od', '50.01']]],
    ['id' => 'in', 'incl' => true, 'od' => '50.01', 'actions' => [['pick', 0], ['pick', 0], ['pick', 0], ['pick', 1], ['qty', 1, '1.5'], ['disc', 0, '100'], ['od', '50.01']]],
    ['id' => 'uom', 'incl' => false, 'od' => '0', 'actions' => [['pick', 2], ['uom', 0, (string)$uom], ['qty', 0, '2'], ['pick', 0], ['price', 1, '1200.555'], ['qty', 1, '0.3333']]],
    ['id' => 'uomin', 'incl' => true, 'od' => '7', 'actions' => [['pick', 2], ['uom', 0, (string)$uom], ['qty', 0, '1.25'], ['disc', 0, '3.33'], ['pick', 1], ['od', '7']]],
    ['id' => 'odall', 'incl' => false, 'od' => '999999', 'free' => true, 'actions' => [['pick', 1], ['disc', 0, '10'], ['od', '999999']]],
    ['id' => 'exp', 'incl' => false, 'od' => '1e2', 'actions' => [['pick', 0], ['od', '1e2']]],
];
$jsIn = ['sales' => array_map(fn($s) => ['id' => $s['id'], 'cfg' => $cfgFor($s['incl']), 'items' => $its, 'actions' => $s['actions']], $scen)];
$node = trim((string)shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
$js = null;
if ($node === '') echo "  node not found: browser checks skipped.\n";
else {
    file_put_contents("{$tmp}/sales.json", json_encode($jsIn));
    $js = json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/_owner2_js.js') . ' ' . escapeshellarg("{$tmp}/sales.json")), true);
    if (!$js) check('the node harness answered', false);
}
$prevSale = (int)Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM sales WHERE tenant_id = ?', [$S]);
foreach ($js['sales'] ?? [] as $i => $res) {
    $sc = $scen[$i];
    Database::query('UPDATE tenants SET vat_inclusive = ? WHERE id = ?', [$sc['incl'] ? 1 : 0, $S]);
    $form = http($port, 'GET', '/sales.php?action=new', $jo)['body'];
    $post = ['csrf_token' => token($form), 'action' => 'create_sale', 'idem_key' => 'own2-' . $sc['id'] . uniqid(), 'payment_method' => 'cash', 'order_discount' => $sc['od'], 'notes' => '', 'location_id' => (string)$mainS] + (!empty($sc['free']) ? ['free_items' => '1'] : []);
    foreach ($res['fields'] as $k => $v) { preg_match('/^items\[(\d+)\]\[(\w+)\]$/', $k, $mm); $post['items'][$mm[1]][$mm[2]] = html_entity_decode($v); }
    $r = http($port, 'POST', '/sales.php', $jo, $post);
    $sale = Database::fetchOne('SELECT id, gross_total, tax_total, discount_total, revenue, cogs FROM sales WHERE tenant_id = ? AND id > ? ORDER BY id DESC LIMIT 1', [$S, $prevSale]);
    if ($sale) $prevSale = (int)$sale['id'];
    $srv = $sale ? ['total' => (int)$sale['gross_total'], 'tax' => (int)$sale['tax_total'], ] + ($res['profit'] === null ? [] : ['profit' => (int)$sale['revenue'] - (int)$sale['cogs']]) : null;
    $mine = ['total' => $res['total'], 'tax' => $res['tax']] + ($res['profit'] === null ? [] : ['profit' => $res['profit']]);
    check("JS totals = server totals: {$sc['id']}", !$res['prevented'] && $r['status'] === 302 && str_contains($r['location'], 'action=receipt') && $srv === $mine, json_encode(['js' => $mine, 'server' => $srv, 'status' => $r['status']]));
    if ($sc['id'] === 'ex') { $exSale = $sale; $exPost = $post; }
}
if ($js) {
    foreach ($js['checks'] as $c) check($c['name'], (bool)$c['ok'], (string)$c['detail']);
    $n0 = (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$S]);
    $exPost['csrf_token'] = token(http($port, 'GET', '/sales.php?action=new', $jo)['body']);
    http($port, 'POST', '/sales.php', $jo, $exPost);
    check('the same form sent twice records one sale', (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$S]) === $n0);
    $fieldsSeen = array_unique(array_map(fn($k) => preg_replace('/^items\[\d+\]\[(\w+)\]$/', '$1', $k), array_keys($js['sales'][2]['fields'])));
    sort($fieldsSeen);
    check('the screen posts the same item fields as before', $fieldsSeen === ['discount', 'product_id', 'quantity', 'unit_price', 'uom_id'], json_encode($fieldsSeen));
}

echo "\n=== E1: receipt and invoice ===\n";
Database::query('UPDATE tenants SET vat_inclusive = 0, business_name = ? WHERE id = ?', ['Shop <script>x</script>', $S]);
$jo = login($port, $uS['Owner']);
$up($jo, $img('s.png', 300, 100));
$brand($jo, ['brand_color' => '#7C3AED', 'brand_powered' => '1']);
$logoS = Branding::for($S)['logo'];
$rc = http($port, 'GET', "/sales.php?action=receipt&id={$exSale['id']}", $jo);
$b = $rc['body'];
check('the receipt shows the logo, the brand colour and the mark', $rc['status'] === 200 && str_contains($b, 'src="' . e(BASE_URL . '/' . $logoS) . '"') && str_contains($b, 'background:#7C3AED') && str_contains($b, 'Powered by <strong'));
check('the receipt total is what was charged', str_contains($b, money((int)$exSale['gross_total'])) && str_contains($b, 'Tax') && str_contains($b, money((int)$exSale['tax_total'])));
check('the business name is escaped', !str_contains($b, '<script>x</script>') && str_contains($b, 'Shop &lt;script&gt;'));
$brand($jo, ['brand_color' => '#7C3AED', 'brand_powered' => '0']);
check('an Enterprise receipt with the mark hidden has no Powered by', !str_contains(http($port, 'GET', "/sales.php?action=receipt&id={$exSale['id']}", $jo)['body'], 'Powered by'));
$brand($jo, ['brand_color' => '#7C3AED', 'brand_powered' => '1']);
$rx = http($port, 'GET', "/sales.php?action=receipt&id={$exSale['id']}", login($port, $uS2['Owner']));
check("another business cannot open the receipt", $rx['status'] === 404 && !str_contains($rx['body'], 'Tax one'), (string)$rx['status']);
$_SESSION['tenant_id'] = $L;
$sl = SaleModel::create($today, [['product_id' => item($L, 'Shop receipt item', 3), 'quantity' => 1, 'unit_price' => 30000]]);
$rl = http($port, 'GET', "/sales.php?action=receipt&id={$sl['sale_id']}", $jl)['body'];
check('a small shop receipt shows its logo and the mark', str_contains($rl, e(BASE_URL . '/' . $lp)) && str_contains($rl, 'Powered by') && str_contains($rl, 'background:#12AB9F'));
Database::query("INSERT INTO customers (tenant_id, name, email, phone, credit_limit) VALUES (?, 'Ada <b>', 'ada@example.test', '08031234567', 0)", [$S]); $cust = (int)Database::lastInsertId();
$form = http($port, 'GET', '/sales.php?action=new', $jo)['body'];
$r = http($port, 'POST', '/sales.php', $jo, ['csrf_token' => token($form), 'action' => 'create_sale', 'idem_key' => 'own2-credit' . uniqid(), 'payment_method' => 'cash', 'customer_id' => (string)$cust, 'payment_type' => 'credit',
    'due_date' => $tomorrow, 'order_discount' => '0', 'location_id' => (string)$mainS, 'items' => [['product_id' => $tp2, 'quantity' => '2', 'unit_price' => '999.99', 'discount' => '0.00']]]);
$inv = Database::fetchOne('SELECT i.id, i.total FROM invoices i JOIN sales s ON s.id = i.sale_id WHERE s.tenant_id = ? AND s.customer_id = ?', [$S, $cust]);
$ip = $inv ? http($port, 'GET', "/invoice_print.php?id={$inv['id']}", $jo) : ['status' => 0, 'body' => ''];
check('a credit sale from the new form raises an invoice in the new design', $inv && $ip['status'] === 200 && str_contains($ip['body'], 'Balance due') && str_contains($ip['body'], money((int)$inv['total'])), $r['status'] . ' ' . $r['location']);
check('the invoice shows the logo, the colour, the mark and escapes the customer', str_contains($ip['body'], e(BASE_URL . '/' . $logoS)) && str_contains($ip['body'], 'background:#7C3AED') && str_contains($ip['body'], 'Powered by') && str_contains($ip['body'], 'Ada &lt;b&gt;'));
check('the invoice email button asks in the app, not a browser dialog', str_contains($ip['body'], 'data-confirm="Email this invoice') && !preg_match('/\b(alert|confirm|prompt)\(/', $ip['body']));
$ix = $inv ? http($port, 'GET', "/invoice_print.php?id={$inv['id']}", login($port, $uS2['Owner'])) : ['status' => 0];
check("another business cannot open the invoice", $ix['status'] === 404, (string)$ix['status']);
$sp = http($port, 'GET', '/settings', $jl)['body'];
check('flashes render as bizz toasts in the layout', str_contains($sp, 'bizz.js') && str_contains($sp, 'busy.js'));
stopTestServer($proc);
array_map('unlink', glob("{$tmp}/*")); @rmdir($tmp);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
