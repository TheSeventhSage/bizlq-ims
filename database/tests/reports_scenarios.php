<?php
// Gate: report totals from the ledger, and the breakdown invariant.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Reports\Reports;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
$_SESSION['tenant_id'] = $T;
Database::query("INSERT INTO tax_classes (tenant_id, name, rate, kind, is_default, is_active) VALUES (?, 'VAT', 7.5, 'standard', 1, 1)", [$T]);
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Rep cat']);
$cat = (int)Database::lastInsertId();
$mk = function (string $n, int $cost, int $price) use ($T, $cat) {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, ?, ?, 'x')", [$T, $cat, $n, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::beginTransaction(); InventoryModel::postMovement($p, 100, 'purchase', null, 'stock', $T, null, $cost); Database::commit();
    return $p;
};
$a = $mk('Rep A', 3000, 10000); $b = $mk('Rep B', 700, 1999);
BusinessDayModel::openDay();
$today = date('Y-m-d');

echo "\n=== P1: a busy day ===\n";
mt_srand(11);
$ids = [];
for ($i = 0; $i < 40; $i++) {
    $r = SaleModel::create($today, [['product_id' => $a, 'quantity' => mt_rand(1, 4), 'unit_price' => 10000, 'discount' => mt_rand(0, 2) ? 0 : mt_rand(1, 900)], ['product_id' => $b, 'quantity' => mt_rand(1, 9) / 4, 'unit_price' => 1999]], '', mt_rand(0, 3) ? [] : ['order_discount' => mt_rand(1, 500)]);
    if ($r['success']) $ids[] = (int)$r['sale_id'];
}
foreach (array_slice($ids, 0, 10) as $k => $sid) {
    $item = Database::fetchOne('SELECT id, quantity FROM sale_items WHERE sale_id = ? ORDER BY id LIMIT 1', [$sid]);
    ReturnModel::create($sid, [['sale_item_id' => $item['id'], 'quantity' => round((float)$item['quantity'] / 3, 4), 'write_off' => $k % 3 === 0]], 'cash', 'r', $T);
}
foreach (array_slice($ids, 10, 4) as $sid) SaleModel::void($sid);
ExpenseModel::create('Fuel', 12345, $today, 'drawer');
$rec = Reports::reconcile($T, $today, $today);
check('the product breakdown adds up to the ledger (revenue and cost)', $rec['ok'], json_encode($rec));
$p = FinancialModel::pnl($today, $today, $T);
$led = Reports::totals($T, $today, $today);
check('P&L revenue, cost and expenses equal the ledger', $p['revenue'] === $led['revenue'] && $p['cogs'] === $led['cogs'] && $p['totalExpenses'] === $led['expenses'], json_encode([$p['revenue'], $led]));
$salesNet = (int)Database::fetchValue("SELECT SUM(revenue) FROM sales WHERE tenant_id = ? AND status = 'completed'", [$T]);
$retNet = (int)Database::fetchValue('SELECT SUM(refund_net) FROM `returns` WHERE tenant_id = ?', [$T]);
check('revenue equals completed sales minus returns, to the kobo', $led['revenue'] === $salesNet - $retNet, "{$led['revenue']} vs " . ($salesNet - $retNet));
check('the dashboard tile reads the same figure', SaleModel::todayRevenue($T) === $led['revenue'] && SaleModel::todayGrossProfit($T) === $led['revenue'] - $led['cogs']);
$vat = TaxModel::vatReport($today, $today, $T);
check('the VAT report net equals P&L revenue', (int)$vat['sales_net'] - (int)$vat['returns_net'] === $p['revenue']);
check('voided sales net to zero in the ledger', (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'revenue' AND reference_type = 'sale' AND reference_id IN (" . implode(',', array_slice($ids, 10, 4)) . ")", [$T]) === (int)Database::fetchValue("SELECT COALESCE(SUM(revenue),0) FROM sales WHERE tenant_id = ? AND status = 'completed' AND id IN (" . implode(',', array_slice($ids, 10, 4)) . ")", [$T]));

echo "
=== P2: every report agrees with the ledger ===
";
$perf = AnalyticsModel::performers($T, $today, $today);
check('analytics by product adds up to the ledger revenue and cost', (int)array_sum(array_column($perf, 'total_revenue')) === $led['revenue'] && (int)array_sum(array_column($perf, 'total_cogs')) === $led['cogs']);
$cats = AnalyticsModel::categoryBreakdown($T, $today, $today);
check('analytics by category adds up to the ledger too', (int)array_sum(array_column($cats, 'revenue')) === $led['revenue']);
check('the daily page shows the ledger revenue', FinancialModel::dailySummary($today, $T)['revenue'] === $led['revenue']);
$tr = array_column(SaleModel::trend(30, $T), null, 'date')[$today] ?? ['revenue' => 0, 'gross_profit' => 0];
check('the 30-day chart agrees with the tiles', (int)$tr['revenue'] === $led['revenue'] && (int)$tr['gross_profit'] === $led['revenue'] - $led['cogs']);
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']);
$csv = http($port, 'GET', "/reports.php?report=sales&from={$today}&to={$today}&export=1", $jo)['body'];
$sum = 0; foreach (preg_split('/\R/', trim($csv)) as $n => $line) { if ($n === 0 || $line === '') continue; $c = str_getcsv($line); if (($c[6] ?? '') === 'completed') $sum += (int)round((float)$c[3] * 100); }
check('the sales report totals the ledger revenue (net of returns)', $sum === $led['revenue'], "{$sum} vs {$led['revenue']}");
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
