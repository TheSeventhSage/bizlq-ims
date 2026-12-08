<?php
// Gate: owner batch 1 (close stock, categories, labels, links, cards).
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
$made = [];
register_shutdown_function(function () use (&$made) {
    foreach ($made as $t) foreach (['financial_ledger', 'sale_items', 'sales', 'expenses', 'closing_stock_records', 'opening_stock_records', 'stock_by_location', 'cost_lots'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE tenant_id = ?", [$t]); } catch (Throwable) {}
    }
});
function biz(string $tier = 'enterprise'): array { global $made; $b = roleBusiness($tier); $made[] = $b[0]; return $b; }
function item(int $t, string $name, float $qty, ?int $cat = null): int {
    if ($cat === null) { Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$t, 'Cat ' . uniqid()]); $cat = (int)Database::lastInsertId(); }
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 10000, 30000, 'x')", [$t, $cat, $name]);
    $p = (int)Database::lastInsertId();
    Database::beginTransaction(); InventoryModel::postMovement($p, $qty, 'adjustment', null, 'stock', $t); Database::commit();
    return $p;
}
function onHand(int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]); }
function expected(string $date, int $t, int $p): ?float {
    foreach (ClosingStockModel::getForDate($date, $t) as $r) if ((int)$r['product_id'] === $p) return (float)$r['expected_qty'];
    return null;
}
function sell(int $p, float $q, array $opts = []): array { return SaleModel::create(date('Y-m-d'), [['product_id' => $p, 'quantity' => $q, 'unit_price' => 30000]], '', $opts); }
// Like http() but sends extra request headers too.
function httpH(int $port, string $method, string $path, string $jar, array $post = [], array $headers = []): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => $headers];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    return ['status' => $st, 'head' => substr($raw, 0, $hs), 'body' => substr($raw, $hs), 'json' => json_decode(substr($raw, $hs), true)];
}
$today = date('Y-m-d');

echo "\n=== O1: close screen stock (expected) ===\n";
[$A, $uA] = biz(); $_SESSION['tenant_id'] = $A;
$D = date('Y-m-d', strtotime('-37 days'));
$P = item($A, 'Old-day item', 10);
$Q = item($A, 'Decimal item', 2.75);
Database::query('UPDATE stock_movements SET created_at = ? WHERE tenant_id = ?', [date('Y-m-d 09:00:00', strtotime($D . ' -1 day')), $A]);
Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', ?)", [$A, $D, $D . ' 08:00:00']);
$s = sell($P, 5);
check('a sale weeks later goes to the old open day', $s['success'] && Database::fetchValue('SELECT sale_date FROM sales WHERE id = ?', [$s['sale_id']]) === $D, json_encode($s));
check('the old open day expects live stock (5), not its end-of-day ledger (10)', expected($D, $A, $P) === 5.0 && onHand($P) === 5.0, 'expected=' . expected($D, $A, $P));
sell($Q, 0.5);
check('decimals: 2.75 less 0.5 expects 2.25', abs(expected($D, $A, $Q) - 2.25) < 0.00001, 'expected=' . expected($D, $A, $Q));
$sold = 0.0; foreach (ClosingStockModel::getForDate($D, $A) as $r) if ((int)$r['product_id'] === $P) $sold = (float)$r['sold_qty'];
check('sold on that day counts the late sale', $sold === 5.0);
[$B] = biz();
$E = date('Y-m-d', strtotime($D . ' -3 days'));
Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', NOW())", [$B, $E]);
check("another business's open day does not make this one's day live", expected($E, $A, $P) === 0.0, 'expected=' . expected($E, $A, $P));
$F = date('Y-m-d', strtotime($D . ' +5 days'));
check('a never-opened past day expects its end-of-day ledger (10)', expected($F, $A, $P) === 10.0, 'expected=' . expected($F, $A, $P));
$_SESSION['tenant_id'] = $A;
Day::close($A, $D, [$P => '5']);
Database::beginTransaction(); InventoryModel::postMovement($P, 3, 'adjustment', null, 'after close', $A); Database::commit();
check('a closed day keeps the saved figure (5) after stock moves on (8)', expected($D, $A, $P) === 5.0 && onHand($P) === 8.0);
check('today with no day open expects live stock (8)', expected($today, $A, $P) === 8.0);
$R = item($A, 'Added after close', 4);
check('a closed day without a saved row for a product uses its ledger (0)', expected($D, $A, $R) === 0.0, 'expected=' . expected($D, $A, $R));
check('the never-opened day after it still reads the ledger, not live', expected($F, $A, $P) === 10.0);
Day::reopen($A, $D);
$s2 = sell($P, 2);
check('a reopened day takes the sale', $s2['success'] && onHand($P) === 6.0);
check('a reopened day expects live stock (6), not the figure saved at the earlier close (5)', expected($D, $A, $P) === 6.0, 'expected=' . expected($D, $A, $P) . ' on hand=' . onHand($P));
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Branch', 0, 1)", [$A]);
$br = (int)Database::lastInsertId();
$M = item($A, 'Two-place item', 6);
Database::beginTransaction(); InventoryModel::postMovement($M, 4, 'adjustment', null, 'branch stock', $A, $br); Database::commit();
$main = (int)Database::fetchValue('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1', [$A]);
$s3 = sell($M, 1.5, ['location_id' => $br]);
$sumLoc = LocationModel::productQtyAt($M, $main, $A) + LocationModel::productQtyAt($M, $br, $A);
check('multi-location: an open day expects the product total over all branches (8.5)', $s3['success'] && expected($D, $A, $M) === 8.5 && abs($sumLoc - 8.5) < 0.0001, 'expected=' . expected($D, $A, $M) . ' sum=' . $sumLoc);

echo "\n=== O2: inline category (JSON) ===\n";
[$H2, $u2] = biz();
[$H, $u] = biz(); $_SESSION['tenant_id'] = $H;
[$proc, $port] = startTestServer();
$jo = login($port, $u['Owner']); $jc = login($port, $u['Cashier']); $ja = login($port, $u['Accountant']); $jo2 = login($port, $u2['Owner']);
$form = http($port, 'GET', '/products/new', $jo);
$tok = token($form['body']);
check('the product form offers a New category modal', $form['status'] === 200 && str_contains($form['body'], 'data-cat-open') && str_contains($form['body'], 'data-cat-modal'));
check('the quick-add box carries the categories address and the form token', (bool)preg_match('#data-cat-quick="[^"]*/categories" data-csrf="' . preg_quote($tok, '#') . '"#', $form['body']));
$cl = http($port, 'GET', "/closing_stock.php?gate=1&date={$D}", login($port, $uA['Owner']))['body'];
check('the close screen for the old open day shows live stock', preg_match('/data-pid="' . $M . '" data-expected="([\d.]+)"/', $cl, $mm) === 1 && (float)$mm[1] === 8.5, $mm[1] ?? 'no row');
$J = ['Accept: application/json'];
$catCount = fn(int $t) => (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE tenant_id = ?', [$t]);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => '  Snacks  '], $J);
$sid = (int)Database::fetchValue("SELECT id FROM categories WHERE tenant_id = ? AND name = 'Snacks'", [$H]);
check('a new category answers JSON with its id and trimmed name', $r['status'] === 200 && str_contains($r['head'], 'application/json') && $r['json'] === ['ok' => true, 'id' => $sid, 'name' => 'Snacks'], $r['status'] . ' ' . $r['body']);
check('...and is audited', (bool)Database::fetchValue("SELECT 1 FROM tenant_audit_log WHERE tenant_id = ? AND action = 'category.create'", [$H]));
$n0 = $catCount($H);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => '   '], $J);
check('an empty name is 422 with a reason', $r['status'] === 422 && ($r['json']['ok'] ?? null) === false && str_contains((string)($r['json']['error'] ?? ''), 'name'), $r['body']);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => 'sNaCkS'], $J);
check('a duplicate name in another case is 422', $r['status'] === 422 && str_contains((string)($r['json']['error'] ?? ''), 'already'), $r['body']);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => str_repeat('a', 101)], $J);
check('a 101-character name is 422', $r['status'] === 422 && ($r['json']['ok'] ?? null) === false);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok], $J);
check('a missing name is 422, not a crash', $r['status'] === 422, (string)$r['status']);
check('none of the refusals created a row', $catCount($H) === $n0);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => str_repeat('é', 100)], $J);
check('100 multibyte characters are accepted', $r['status'] === 200 && ($r['json']['name'] ?? '') === str_repeat('é', 100), $r['body']);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => '<b>Bold</b> & "q"'], $J);
check('markup in a name comes back as JSON data', $r['status'] === 200 && ($r['json']['name'] ?? '') === '<b>Bold</b> & "q"' && str_contains($r['head'], 'application/json'));
$n1 = $catCount($H);
$r = httpH($port, 'POST', '/categories', $jo, ['name' => 'No token'], $J);
check('no form token is refused (403) and nothing is saved', $r['status'] === 403 && $catCount($H) === $n1, (string)$r['status']);
$r = httpH($port, 'POST', '/categories', $jo, ['csrf_token' => 'forged', 'name' => 'Bad token'], $J);
check('a wrong form token is refused too', $r['status'] === 403 && $catCount($H) === $n1);
$tc = token(http($port, 'GET', '/index.php', $jc)['body']);
$r = httpH($port, 'POST', '/categories', $jc, ['csrf_token' => $tc, 'name' => 'Cashier cat'], $J);
check('a Cashier without products.manage is refused (403)', $r['status'] === 403 && $catCount($H) === $n1, (string)$r['status']);
check('...and the refusal is never ok:true', ($r['json']['ok'] ?? false) !== true);
$t2 = token(http($port, 'GET', '/products/new', $jo2)['body']);
$r = httpH($port, 'POST', '/categories', $jo2, ['csrf_token' => $t2, 'name' => 'Snacks'], $J);
$sid2 = (int)Database::fetchValue("SELECT id FROM categories WHERE tenant_id = ? AND name = 'Snacks'", [$H2]);
check('another business can use the same name and gets its own id', $r['status'] === 200 && ($r['json']['id'] ?? 0) === $sid2 && $sid2 !== $sid);
$r = httpH($port, 'POST', "/categories/{$sid}", $jo, ['csrf_token' => $tok, 'name' => 'Snacks & bites'], $J);
check('a JSON rename keeps the id', $r['status'] === 200 && ($r['json']['id'] ?? 0) === $sid && ($r['json']['name'] ?? '') === 'Snacks & bites', $r['body']);
$r = httpH($port, 'POST', "/categories/{$sid2}", $jo, ['csrf_token' => $tok, 'name' => 'Hijack'], $J);
check("renaming another business's category is refused", $r['status'] === 422 && Database::fetchValue('SELECT name FROM categories WHERE id = ?', [$sid2]) === 'Snacks');
$r = http($port, 'POST', '/categories', $jo, ['csrf_token' => $tok, 'name' => 'Plain form']);
check('without the JSON header the form still redirects (303)', $r['status'] === 303 && $catCount($H) === $n1 + 1);
$np = (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE tenant_id = ?', [$H]);
$r = http($port, 'POST', '/products', $jo, ['csrf_token' => $tok, 'name' => 'Needs cat', 'category_id' => 'new', 'unit' => 'pieces', 'selling_price' => '10', 'cost_price' => '5', 'quantity' => '0']);
check('a product posted with "new" as category is refused, not saved', $r['status'] === 422 && (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE tenant_id = ?', [$H]) === $np, (string)$r['status']);
$home = http($port, 'GET', '/index.php', $jo)['body'];
$pc = strpos($home, '>Categories<'); $pe = strpos($home, 'Products and Stock'); $pp = strpos($home, '>Products<'); $pm = strpos($home, '>Money<');
check('Stock, Products and Categories sit under "Products and Stock"', $pc !== false && $pp !== false && $pe !== false && $pe < $pp && $pp < $pc && $pc < $pm);
check('Count the till is under More, not the main groups', !str_contains($home, 'Count the till') || strpos($home, 'Count the till') > strpos($home, '>More<'));
check('...and only once (not also under More)', substr_count($home, '>Categories<') === 1);

echo "\n=== O3: Miscellaneous (Other) everywhere ===\n";
Database::query("INSERT INTO business_days (tenant_id, `date`, status, opened_at) VALUES (?, ?, 'open', NOW())", [$H, $today]);
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$H, 'Shop cat']);
$cH = (int)Database::lastInsertId();
$PH = item($H, 'Shop item', 1234.5, $cH);
$sale = sell($PH, 1);
$eid = ExpenseModel::create('Miscellaneous', 50000, $today, 'odd job');
check('the stored category is still Miscellaneous', Database::fetchValue('SELECT category FROM expenses WHERE id = ?', [$eid]) === 'Miscellaneous' && ExpenseModel::label('Miscellaneous') === 'Miscellaneous (Other)' && ExpenseModel::label('Rent') === 'Rent');
$ex = http($port, 'GET', "/expenses.php?from={$today}&to={$today}", $jo)['body'];
check('expenses page: options keep the stored value but show the label', str_contains($ex, '<option value="Miscellaneous" >Miscellaneous (Other)</option>') || (bool)preg_match('#<option value="Miscellaneous"[^>]*>Miscellaneous \(Other\)</option>#', $ex));
check('expenses page: the list and summary show the label, never the bare word', substr_count($ex, 'Miscellaneous (Other)') >= 4 && !preg_match('#>\s*Miscellaneous\s*<#', $ex), (string)substr_count($ex, 'Miscellaneous (Other)'));
$ef = http($port, 'GET', '/expenses.php?category=Miscellaneous', $jo)['body'];
check('filtering by the stored value still finds it', str_contains($ef, 'odd job'));
$tok = token($ex);
$r = http($port, 'POST', '/expenses.php', $jo, ['csrf_token' => $tok, 'action' => 'create', 'category' => 'Miscellaneous (Other)', 'amount' => '10', 'expense_date' => $today, 'description' => 'label as value']);
check('the label itself is not accepted as a category', !Database::fetchValue("SELECT 1 FROM expenses WHERE tenant_id = ? AND category LIKE 'Miscellaneous (%'", [$H]));
$fin = http($port, 'GET', "/financial.php?daily={$today}", $jo)['body'];
check('profit & loss and the daily summary show the label', substr_count($fin, 'Miscellaneous (Other)') >= 2 && !preg_match('#>\s*Miscellaneous\s*<#', $fin), (string)substr_count($fin, 'Miscellaneous (Other)'));
$rep = http($port, 'GET', "/reports.php?report=expenses&from={$today}&to={$today}", $jo)['body'];
check('the expense report shows the label too', str_contains($rep, 'odd job') && str_contains($rep, 'Miscellaneous (Other)'), 'report shows bare "Miscellaneous"');

check('the P&L CSV shows the label', str_contains(FinancialModel::exportCsv($today, $today), 'Miscellaneous (Other)'));
$csv = http($port, 'GET', "/reports.php?report=expenses&from={$today}&to={$today}&export=1", $jo)['body'];
check('the expense report CSV shows the label', str_contains($csv, 'Miscellaneous (Other)'));

echo "\n=== O4: sale links from the Daily Summary ===\n";
$sid = (int)$sale['sale_id']; $from = date('Y-m-01'); $to = $today;
$fin = http($port, 'GET', "/financial.php?daily={$today}&from={$from}&to={$to}", $jo)['body'];
$want = "sales.php?action=view&amp;id={$sid}&amp;back=financial&amp;daily={$today}&amp;from={$from}&amp;to={$to}";
check('a Daily Summary sale links to the sale with the dates', str_contains($fin, $want) && str_contains($fin, 'id="daily-summary"'));
$v = http($port, 'GET', "/sales.php?action=view&id={$sid}&back=financial&daily={$today}&from={$from}&to={$to}", $jo)['body'];
check('the sale offers Back to Daily Summary with the same dates', str_contains($v, "financial.php?daily={$today}&amp;from={$from}&amp;to={$to}#daily-summary\"") && str_contains($v, 'Back to Daily Summary') && !str_contains($v, 'Back to Sales'));
$bad = http($port, 'GET', "/sales.php?action=view&id={$sid}&back=financial&daily=" . rawurlencode($today . '"><script>alert(1)</script>') . '&from=' . rawurlencode('javascript:alert(1)') . '&to=2026-02-30', $jo);
check('hostile or impossible dates are dropped from the link', $bad['status'] === 200 && str_contains($bad['body'], 'financial.php?#daily-summary"') && !str_contains($bad['body'], '<script>alert(1)') && !str_contains($bad['body'], 'javascript:alert'));
$arr = http($port, 'GET', "/sales.php?action=view&id={$sid}&back=financial&daily[]=x&from[a]=1", $jo);
check('array parameters do not break the page', $arr['status'] === 200 && str_contains($arr['body'], 'Back to Daily Summary') && !str_contains($arr['body'], 'Array to string'), (string)$arr['status']);
$other = http($port, 'GET', "/sales.php?action=view&id={$sid}&back=" . rawurlencode('https://evil.test') . "&daily={$today}", $jo)['body'];
check('any other back value keeps Back to Sales', str_contains($other, 'Back to Sales') && !str_contains($other, 'evil.test'));
$finBad = http($port, 'GET', '/financial.php?daily=' . rawurlencode('x"><svg onload=1>') . '&from=' . rawurlencode('1 OR 1=1'), $jo);
check('the summary page ignores hostile dates and links with safe ones', $finBad['status'] === 200 && !str_contains($finBad['body'], '<svg onload') && str_contains($finBad['body'], "daily={$today}&amp;from=" . date('Y-m-01')));
$Hx = http($port, 'GET', "/sales.php?action=view&id={$sid}&back=financial&daily={$today}", $jo2);
check("another business cannot open the sale through the link", !str_contains($Hx['body'], 'Back to Daily Summary') && !str_contains($Hx['body'], 'Shop item'));

echo "\n=== O5: dashboard cards ===\n";
$titles = ['Total stock value', 'Total sales today', 'Total expenses today', 'Net profit today', '>Total sales<', '>Total expenses<', '>Gross profit<', 'dash-profit'];
$ho = http($port, 'GET', '/index.php', $jo)['body'];
check('the Owner sees every dashboard figure and both graphs', count(array_filter($titles, fn($t) => str_contains($ho, $t))) === count($titles) && str_contains($ho, 'dash-chart'));
check('the old card titles are gone', !str_contains($ho, '>Inventory value<') && !str_contains($ho, '>Revenue today<'));
$hc = http($port, 'GET', '/index.php', $jc)['body'];
check('a Cashier sees no stock value or profit cards', !str_contains($hc, 'Total stock value') && !str_contains($hc, 'Gross profit') && !str_contains($hc, 'Net profit today') && !str_contains($hc, 'dash-profit'));
check('...but still sees products, sales and expenses today', str_contains($hc, 'Total products') && str_contains($hc, 'Total sales today') && str_contains($hc, 'Total expenses today'));
$ha = http($port, 'GET', '/index.php', $ja)['body'];
check('an Accountant (financials.view) sees the money cards', str_contains($ha, 'Total stock value') && str_contains($ha, 'Net profit today'));

echo "\n=== O6: set stock to a new count ===\n";
$inv = http($port, 'GET', '/inventory.php', $jo)['body'];
check('Adjust passes the current stock as plain text (no thousands comma)', str_contains($inv, "openAdjust({$PH}, &quot;Shop item&quot;, &quot;1233.5&quot;)"));
check('the modal posts the count and the figure it showed', str_contains($inv, 'name="count"') && str_contains($inv, 'name="seen"') && str_contains($inv, 'data-onhand='));
$oh = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$PH}&loc=", $jo, [], ['Accept: application/json']);
check('the modal reads live stock for the product', ($oh['json'] ?? null) === ['ok' => true, 'qty' => '1233.5', 'sn' => false], $oh['body']);
$tok = token($inv);
$post = fn(string $jar, array $f) => http($port, 'POST', '/inventory.php', $jar, $f + ['csrf_token' => $tok, 'note' => 'counted', 'reason' => 'correction']);
$post($jo, ['product_id' => $PH, 'count' => '1200', 'seen' => '1233.5']);
check('new count 1200 against shown 1233.5 leaves 1200', onHand($PH) === 1200.0, (string)onHand($PH));
$post($jo, ['product_id' => $PH, 'count' => '1100', 'seen' => '1233.5']);
check('a count against a stale figure is refused', onHand($PH) === 1200.0, (string)onHand($PH));
foreach (['1,5', '-1', '1.23456', '', 'abc'] as $bad) $post($jo, ['product_id' => $PH, 'count' => $bad, 'seen' => '1200']);
check('bad counts (comma, minus, 5 decimals, empty, text) change nothing', onHand($PH) === 1200.0, (string)onHand($PH));
$post($jo, ['product_id' => $PH, 'count' => '1199.9999', 'seen' => '1200']);
check('four decimals are kept exactly', abs(onHand($PH) - 1199.9999) < 0.00001, (string)onHand($PH));
$post($jo, ['product_id' => $PH, 'count' => '5', 'seen' => '1199.9999', 'reason' => '']);
check('a count with no reason is refused', abs(onHand($PH) - 1199.9999) < 0.00001);
$tcInv = token(http($port, 'GET', '/inventory.php', $jc)['body']);
http($port, 'POST', '/inventory.php', $jc, ['csrf_token' => $tcInv, 'product_id' => $PH, 'count' => '1', 'seen' => '1199.9999', 'note' => 'cashier', 'reason' => 'correction']);
check('a Cashier without stock.adjust cannot set the count', abs(onHand($PH) - 1199.9999) < 0.00001, (string)onHand($PH));
$P2x = item($H2, 'Their item', 9);
$post($jo, ['product_id' => $P2x, 'count' => '0', 'seen' => '0']);
$post($jo, ['product_id' => $P2x, 'count' => '0', 'seen' => '9']);
check("another business's product cannot be counted", onHand($P2x) === 9.0, (string)onHand($P2x));
$_SESSION['tenant_id'] = $H;
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Branch', 0, 1)", [$H]);
$brH = (int)Database::lastInsertId();
$mainH = (int)Database::fetchValue('SELECT id FROM locations WHERE tenant_id = ? AND is_main = 1', [$H]);
$MH = item($H, 'Branch item', 6, $cH);
Database::beginTransaction(); InventoryModel::postMovement($MH, 4, 'adjustment', null, 'branch', $H, $brH); Database::commit();
$inv = http($port, 'GET', '/inventory.php', $jo)['body'];
$ohB = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$MH}&loc={$brH}", $jo, [], ['Accept: application/json'])['json'];
$ohM = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$MH}&loc={$mainH}", $jo, [], ['Accept: application/json'])['json'];
$ohT = httpH($port, 'GET', "/inventory.php?ajax=onhand&pid={$MH}&loc=", $jo, [], ['Accept: application/json'])['json'];
check('with branches the modal reads stock per branch (Branch 4, Main 6, all 10)', ($ohB['qty'] ?? '') === '4' && ($ohM['qty'] ?? '') === '6' && ($ohT['qty'] ?? '') === '10' && str_contains($inv, 'name="location_id"'), json_encode([$ohB, $ohM, $ohT]));
$post($jo, ['product_id' => $MH, 'location_id' => $brH, 'count' => '3', 'seen' => '4']);
$atBr = LocationModel::productQtyAt($MH, $brH, $H);
check('counting 3 at the Branch leaves the Branch at 3 and Main untouched', abs($atBr - 3) < 0.0001 && onHand($MH) === 9.0, "branch={$atBr} total=" . onHand($MH));
$post($jo, ['product_id' => $MH, 'location_id' => $brH, 'count' => '1', 'seen' => '9']);
check('the all-branches figure is not accepted as the Branch figure', abs(LocationModel::productQtyAt($MH, $brH, $H) - 3) < 0.0001);
stopTestServer($proc);

echo "\n=== O7: browser logic in node ===\n";
$node = trim((string)shell_exec(PHP_OS_FAMILY === 'Windows' ? 'where node 2>NUL' : 'command -v node 2>/dev/null'));
if ($node === '') echo "  node not found: browser checks skipped.\n";
else foreach ((array)json_decode((string)shell_exec('node ' . escapeshellarg(__DIR__ . '/_owner1_js.js')), true) as $c) check($c['name'], (bool)$c['ok'], (string)$c['detail']);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
