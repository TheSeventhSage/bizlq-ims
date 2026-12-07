<?php
// Gate: holding cost - valued losses, days of stock, the estimate.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Reports\Holding;
use Ims\Modules\Stock\Stock;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = [];
register_shutdown_function(function () use (&$made) {
    foreach ($made as $t) foreach (['sale_cost_lots', 'sale_tenders', 'sale_items', 'sales', 'financial_ledger', 'cost_lots', 'stock_by_location', 'closing_stock_records', 'opening_stock_records'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE tenant_id = ?", [$t]); } catch (Throwable) {}
    }
});
function biz(string $costing): array {
    global $made; $b = roleBusiness('enterprise'); $made[] = $b[0];
    setting($b[0], 'day.mode', 'auto'); setting($b[0], 'stock.costing', $costing);
    return $b;
}
function item(int $t, string $name, float $qty, int $cost): int {
    Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$t, 'Cat ' . uniqid()]);
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, ?, 30000, 'pcs')", [$t, (int)Database::lastInsertId(), $name, $cost]);
    $p = (int)Database::lastInsertId();
    if ($qty > 0) Database::transaction(fn() => Stock::post($t, $p, $qty, 'purchase', null, 'stock', null, $cost));
    return $p;
}
function onHand(int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]); }
function lastMove(int $p): array { return Database::fetchOne('SELECT reason, value, notes FROM stock_movements WHERE product_id = ? ORDER BY id DESC LIMIT 1', [$p]) ?? []; }

echo "\n=== H1: losses carry a reason and a cost ===\n";
[$T, $u] = biz('simple');
$P = item($T, 'Rice', 10, 10000);
[$proc, $port] = startTestServer();
$jo = login($port, $u['Owner']);
$tok = token(http($port, 'GET', '/inventory.php', $jo)['body']);
$adj = fn(array $f) => http($port, 'POST', '/inventory.php', $jo, $f + ['csrf_token' => $tok]);
$adj(['product_id' => $P, 'count' => '7', 'seen' => '10', 'reason' => 'damaged']);
$m = lastMove($P);
check('a loss keeps its reason and cost (3 at N100 is N300), with the reason as the note', onHand($P) === 7.0 && $m['reason'] === 'damaged' && (int)$m['value'] === -30000 && $m['notes'] === 'Damaged', json_encode($m));
$adj(['product_id' => $P, 'count' => '9', 'seen' => '7', 'reason' => 'damaged']);
check('"damaged" cannot explain more stock', onHand($P) === 7.0);
$adj(['product_id' => $P, 'count' => '6', 'seen' => '7']);
check('a change with no reason is refused', onHand($P) === 7.0);
$adj(['product_id' => $P, 'count' => '8', 'seen' => '7', 'reason' => 'found', 'note' => 'behind the shelf']);
$m = lastMove($P);
check('found stock keeps its own note and a positive cost', onHand($P) === 8.0 && $m['reason'] === 'found' && (int)$m['value'] === 10000 && $m['notes'] === 'behind the shelf', json_encode($m));
$inv = http($port, 'GET', '/inventory.php', $jo)['body'];
check('the adjust sheet asks why, and the note is optional', str_contains($inv, 'Why is stock lower?') && str_contains($inv, 'value="missing"') && str_contains($inv, 'Note (optional)'));

echo "\n=== H2: the cost follows the costing method ===\n";
[$F] = biz('fifo'); $_SESSION['tenant_id'] = $F;
$PF = item($F, 'Oil', 2, 10000);
Database::transaction(fn() => Stock::post($F, $PF, 2, 'purchase', null, 'second lot', null, 20000));
Database::transaction(fn() => Stock::countIfUnchanged($F, $PF, '1', '4', 'Expired', null, 'expired'));
check('FIFO: losing 3 takes the oldest lots (2 at N100 + 1 at N200 = N400)', (int)lastMove($PF)['value'] === -40000, json_encode(lastMove($PF)));
[$A] = biz('average'); $_SESSION['tenant_id'] = $A;
$PA = item($A, 'Sugar', 2, 10000);
Database::transaction(fn() => Stock::post($A, $PA, 2, 'purchase', null, 'second lot', null, 20000));
Database::transaction(fn() => Stock::countIfUnchanged($A, $PA, '3', '4', 'Missing', null, 'missing'));
check('average: losing 1 costs the average (N150)', (int)lastMove($PA)['value'] === -15000, json_encode(lastMove($PA)));
$_SESSION['tenant_id'] = $T;
Database::transaction(fn() => Stock::count($T, $P, '5', 'closing_adjustment', null, 'Closing count'));
$m = lastMove($P);
check('a count difference is recorded as "count" with its cost', $m['reason'] === 'count' && (int)$m['value'] === -30000, json_encode($m));
check('sales and purchases carry no adjustment cost', Database::fetchValue("SELECT COUNT(*) FROM stock_movements WHERE tenant_id = ? AND movement_type = 'purchase' AND value IS NOT NULL", [$T]) == 0);

echo "\n=== H3: the holding-cost figures ===\n";
[$R, $ur] = biz('simple'); $_SESSION['tenant_id'] = $R;
$fast = item($R, 'Fast', 100, 10000);
$slow = item($R, 'Slow', 50, 20000);
$dead = item($R, 'Dead', 10, 50000);
Database::query("UPDATE stock_movements SET created_at = NOW() - INTERVAL 40 DAY WHERE tenant_id = ?", [$R]);
$sale = SaleModel::create(date('Y-m-d'), [['product_id' => $fast, 'quantity' => 60, 'unit_price' => 30000], ['product_id' => $slow, 'quantity' => 5, 'unit_price' => 30000]]);
check('the test sale went through', !empty($sale['success']), json_encode($sale));
Database::transaction(fn() => Stock::countIfUnchanged($R, $dead, '9', '10', 'Broken', null, 'damaged'));
$today = date('Y-m-d');
$h = Holding::report($R, date('Y-m-d', strtotime('-29 days')), $today, 20);
// Stock now: Fast 40 x 100 + Slow 45 x 200 + Dead 9 x 500 = 4,000 + 9,000 + 4,500 = N17,500.
check('stock value is quantity x cost (N17,500)', $h['stock_value'] === 1750000, (string)$h['stock_value']);
check('the monthly estimate is value x 20% / 12 (N291.67)', $h['monthly'] === 29167, (string)$h['monthly']);
check('stock that did not sell is called out (Dead: N4,500 -> N75 a month)', $h['dead_value'] === 450000 && $h['dead_monthly'] === 7500, json_encode([$h['dead_value'], $h['dead_monthly']]));
// Cost of goods 60 x 100 + 5 x 200 = N7,000; average stock (start 25,000 + end 17,500) / 2 = N21,250.
check('cost of goods sold in the period is N7,000', $h['cogs'] === 700000, (string)$h['cogs']);
check('days of stock = average value x days / cost of goods (21,250 x 30 / 7,000 = 91.1)', $h['days_of_stock'] === 91.1, (string)$h['days_of_stock']);
check('losses add up by reason (Damaged N500)', $h['losses'] === 50000 && $h['by_reason'][0]['label'] === 'Damaged' && $h['by_reason'][0]['value'] === 50000, json_encode($h['by_reason']));
check('opening stock is not counted as found', $h['found'] === 0);
$names = array_column($h['slowest'], 'name');
check('slowest first: unsold stock, then the longest-lasting', $names === ['Dead', 'Slow', 'Fast'], json_encode($h['slowest']));

echo "\n=== H4: the page ===\n";
$jr = login($port, $ur['Owner']);
$pg = http($port, 'GET', '/holding_cost.php', $jr);
check('the page shows the monthly estimate and the three figures', $pg['status'] === 200 && str_contains($pg['body'], 'Holding your stock costs about') && str_contains($pg['body'], '291.67')
    && str_contains($pg['body'], 'Days of stock') && str_contains($pg['body'], 'Lost stock') && str_contains($pg['body'], 'Losses by reason'), (string)$pg['status']);
check('the period can be 90 days', http($port, 'GET', '/holding_cost.php?days=90', $jr)['status'] === 200);
$jc = login($port, $ur['Cashier']);
check('a Cashier without financials.view is refused', http($port, 'GET', '/holding_cost.php', $jc)['status'] === 403);
setting($R, 'stock.carrying_rate', 30);
check('the rate comes from Settings (30% -> N437.50)', str_contains(http($port, 'GET', '/holding_cost.php', $jr)['body'], '437.50'));
check('the menu links to the page', str_contains(http($port, 'GET', '/holding_cost.php', $jr)['body'], 'href="' . BASE_URL . '/holding_cost.php"') || str_contains($pg['body'], 'holding_cost.php"'));
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
