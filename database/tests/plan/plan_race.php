<?php
// Plan RACE: two people at once, forced to clash by a held row lock.
require __DIR__ . '/_plan.php';
$today = date('Y-m-d');

function holdLock(string $sql): PDO
{
    global $holderThread;
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $holderThread = (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
    $pdo->beginTransaction();
    $pdo->query($sql)->fetchAll();
    return $pdo;
}
function startPeople(array $list): array
{
    $out = [];
    foreach ($list as $k => $args) {
        $p = proc_open([PHP_BINARY, __DIR__ . '/_race_child.php', json_encode($args)], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        $out[$k] = [$p, $pipes];
    }
    return $out;
}
// Lock waits of this test's own child connections only.
function waitingCount(): int
{
    global $holderThread;
    return (int)Database::fetchValue("SELECT COUNT(*) FROM information_schema.innodb_trx t JOIN information_schema.processlist p ON p.id = t.trx_mysql_thread_id
                                      WHERE t.trx_state = 'LOCK WAIT' AND p.db = ? AND p.id NOT IN (CONNECTION_ID(), ?)", [DB_NAME, (int)$holderThread]);
}
function waitingAtLock(int $n): bool
{
    for ($i = 0; $i < 100; $i++) { if (waitingCount() >= $n) return true; usleep(100000); }
    return false;
}
function finish(array $people): array
{
    $r = [];
    foreach ($people as $k => [$p, $pipes]) {
        $raw = stream_get_contents($pipes[1]);
        $r[$k] = trim(preg_replace('/\s*(PHP )?Warning:\s+Module "[^"]+" is already loaded in Unknown on line \d+/', '', $raw));
        proc_close($p);
    }
    return $r;
}
// Child output is "result@microtime"; returns [result, time].
function outcome(string $s): array
{
    $at = strrpos($s, '@');
    return $at === false ? [$s, 0.0] : [substr($s, 0, $at), (float)substr($s, $at + 1)];
}
function revenue(int $t): int { return (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'revenue'", [$t]); }

echo "\n=== RACE-01: two returns of the same line at once (F-051) ===\n";
$T = planTenant('race-ret'); $U = planUser($T, 'pr_ret_' . uniqid()); asTenant($T, $U); BusinessDayModel::openDay();
$p = planProduct($T, 'Peak Milk', 50000, 30000, 10);
$s = SaleModel::create($today, [['product_id' => $p, 'quantity' => 5, 'unit_price' => 50000]]);
$item = (int)Database::fetchValue('SELECT id FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
$h = holdLock("SELECT * FROM inventory WHERE product_id = {$p} FOR UPDATE");
$people = startPeople(['A' => ['do' => 'return', 'tenant' => $T, 'user' => $U, 'sale' => $s['sale_id'], 'item' => $item, 'qty' => 4],
                       'B' => ['do' => 'return', 'tenant' => $T, 'user' => $U, 'sale' => $s['sale_id'], 'item' => $item, 'qty' => 4]]);
$parked = waitingAtLock(2); $h->commit(); $r = finish($people);
$ret = (float)Database::fetchValue('SELECT COALESCE(SUM(quantity),0) FROM return_lines WHERE sale_item_id = ?', [$item]);
tcase('RACE-01', 'two returns of 4 from a sale of 5: only one is accepted', $parked ? $ret <= 5 : null,
      "A {$r['A']}; B {$r['B']}; returned {$ret} of 5; stock " . onHand($p) . ' from 10', 'F-051');

echo "\n=== RACE-02: the day closes while a sale is in progress (F-059) ===\n";
$T = planTenant('race-day'); $U = planUser($T, 'pr_day_' . uniqid()); asTenant($T, $U); BusinessDayModel::openDay();
$p = planProduct($T, 'Indomie', 50000, 30000, 10);
$h = holdLock("SELECT * FROM inventory WHERE product_id = {$p} FOR UPDATE");
$sale = startPeople(['C' => ['do' => 'sale_as_page', 'tenant' => $T, 'user' => $U, 'product' => $p]]);
$parked = waitingAtLock(1);
$close = startPeople(['X' => ['do' => 'close_day', 'tenant' => $T, 'user' => $U]]);
// Let the closer either finish (no lock) or park behind the sale.
for ($i = 0; $i < 30 && proc_get_status($close['X'][0])['running'] && waitingCount() < 2; $i++) usleep(100000);
$h->commit();
$r = finish($sale) + finish($close);
[$saleRes, $saleAt] = outcome($r['C']); [$closeRes, $closeAt] = outcome($r['X']);
// Safe: the sale is refused, or the close waited for it to finish.
$safe = str_starts_with($saleRes, 'refused') || ($saleRes === 'ok' && $closeRes === 'ok' && $closeAt >= $saleAt);
tcase('RACE-02', 'a day close never slips in under a sale that is still being saved', $parked ? $safe : null,
      sprintf('sale %s, close %s, close finished %+.2fs after the sale', $saleRes, $closeRes, $closeAt - $saleAt), 'F-059');

echo "\n=== RACE-03: two Owners deactivate each other at once (F-061) ===\n";
$T = planTenant('race-own'); $U1 = planUser($T, 'pr_o1_' . uniqid()); $U2 = planUser($T, 'pr_o2_' . uniqid()); asTenant($T, $U1);
$h = holdLock("SELECT * FROM users WHERE id IN ({$U1},{$U2}) FOR UPDATE");
$people = startPeople(['O1' => ['do' => 'deactivate', 'tenant' => $T, 'user' => $U1, 'target' => $U2],
                       'O2' => ['do' => 'deactivate', 'tenant' => $T, 'user' => $U2, 'target' => $U1]]);
$parked = waitingAtLock(2); $h->commit(); $r = finish($people);
$left = UserModel::ownerCount($T);
tcase('RACE-03', 'at least one active Owner remains', $parked ? $left >= 1 : null, "O1 {$r['O1']}; O2 {$r['O2']}; active Owners left {$left}", 'F-061');

echo "\n=== RACE-04: void after a partial return (F-050) ===\n";
$T = planTenant('race-void'); $U = planUser($T, 'pr_void_' . uniqid()); asTenant($T, $U); BusinessDayModel::openDay();
$p = planProduct($T, 'Semovita', 50000, 30000, 20);
$s = SaleModel::create($today, [['product_id' => $p, 'quantity' => 10, 'unit_price' => 50000]]);
$item = (int)Database::fetchValue('SELECT id FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
ReturnModel::create($s['sale_id'], [['sale_item_id' => $item, 'quantity' => 4]], 'cash', 'test');
$v = SaleModel::void($s['sale_id']);
tcase('RACE-04', 'a sale with a return cannot be voided; stock and revenue stay true', !$v['success'] && abs(onHand($p) - 14) < 0.001,
      'void ' . ($v['success'] ? 'allowed' : 'refused') . '; stock ' . onHand($p) . ' (true 14 before void, 20 after); revenue N' . number_format(revenue($T) / 100), 'F-050');

echo "\n=== RACE-05: two credit sales at once, invoice numbers (F-052) ===\n";
$T = planTenant('race-inv', 'enterprise'); Database::query('UPDATE tenants SET enterprise_eligible = 1, tier_activated_at = NOW() WHERE id = ?', [$T]);
$U = planUser($T, 'pr_inv_' . uniqid()); asTenant($T, $U);
if (method_exists('LocationModel', 'ensureMain')) LocationModel::ensureMain($T);
BusinessDayModel::openDay();
$p = planProduct($T, 'Golden Penny', 50000, 30000, 10);
[$ok, $cust] = CustomerModel::create(['name' => 'Race Customer', 'phone' => '0803 555 0199', 'credit_limit' => 100000000]);
$h = holdLock("SELECT * FROM inventory WHERE product_id = {$p} FOR UPDATE");
$people = startPeople(['A' => ['do' => 'credit_sale', 'tenant' => $T, 'user' => $U, 'product' => $p, 'customer' => $cust],
                       'B' => ['do' => 'credit_sale', 'tenant' => $T, 'user' => $U, 'product' => $p, 'customer' => $cust]]);
$parked = waitingAtLock(2); $h->commit(); $r = finish($people);
$inv = array_column(Database::fetchAll('SELECT invoice_number FROM invoices WHERE tenant_id = ?', [$T]), 'invoice_number');
tcase('RACE-05', 'two credit sales at once both succeed with different invoice numbers', $parked ? count(array_unique($inv)) === 2 : null,
      "A {$r['A']}; B " . substr($r['B'], 0, 90) . '; invoices ' . implode(',', $inv), 'F-052');
