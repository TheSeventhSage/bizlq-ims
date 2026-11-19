<?php
/**
 * Order page gate (the public order request page and the Orders screen).
 *
 *   A  the address: valid, reserved and taken names; the page exists only while switched on; a lapsed plan reads as closed
 *   B  taking a request: price from the database, totals, phone and name rules, stock, other businesses' items, caps
 *   C  confirming: one sale, stock out, no double sale, a refusal puts the order back, cancel, customer sync pointer
 *   D  over real HTTP: 404 when off, the page, no cost leaked, CSRF, honeypot, rate limit, confirmation page, staff screen
 *
 *   php database/tests/order_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=1');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = [];
function makeTenant(string $suffix, string $tier = 'smb', int $crm = 0, string $plan = 'pro'): int {
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, crm_enabled) VALUES (?,?,?,'override',?,?)", ["__ORDER_TEST__ {$suffix}", "or{$suffix}@bizlq.local", $plan, $tier, $crm]);
    $id = (int)Database::lastInsertId(); $made[] = $id; return $id;
}
function makeUser(int $t, string $name): int {
    Database::query("INSERT INTO users (tenant_id, role_id, username, email, email_verified, password_hash) VALUES (?, ?, ?, ?, 1, ?)", [$t, ownerRole($t), $name, "{$name}@or.test", password_hash('pw-123456', PASSWORD_BCRYPT)]);
    return (int)Database::lastInsertId();
}
function makeProduct(int $t, string $name, int $price, int $cost, int $qty): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'OrCat ' . uniqid()]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$t, $c, $name, $cost, $price]);
    $p = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    return $p;
}
function useTenant(int $t, ?int $user = null): void { $_SESSION['tenant_id'] = $t; if ($user) $_SESSION['user_id'] = $user; Permission::flush(); Crm::flush(); }
function stock(int $p): float { return (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$p]); }
register_shutdown_function(function () use (&$made) {
    foreach ($made as $id) {
        foreach (['order_lines', 'orders', 'integration_feed', 'customers', 'financial_ledger', 'sale_items', 'sales', 'stock_movements', 'opening_stock_records', 'closing_stock_records', 'business_days', 'inventory', 'products', 'categories', 'tenant_audit_log', 'users', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$id]); } catch (Throwable $e) {}
        }
    }
    try { Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'order-%' OR bucket LIKE 'login:%'"); } catch (Throwable $e) {}
    fwrite(STDOUT, "\nCleaned up " . count($made) . " test tenant(s).\n");
});
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'order-%' OR bucket LIKE 'login:%'");

$suffix = substr(bin2hex(random_bytes(3)), 0, 6);
$T  = makeTenant('shop'); $uT = makeUser($T, 'or_shop');
$TB = makeTenant('other'); $uB = makeUser($TB, 'or_other');
$TC = makeTenant('crm', 'smb', 1); $uC = makeUser($TC, 'or_crm');
$TX = makeTenant('lapsed', 'smb', 0, 'free');
$slug = "shop-{$suffix}";
$P1 = makeProduct($T, 'Peak Milk 400g', 120000, 90000, 50);        // N1,200.00, cost N900.00
$P2 = makeProduct($T, 'Indomie Carton', 750000, 600000, 10);
$P3 = makeProduct($T, 'Sold Out Item', 50000, 30000, 0);
$PB = makeProduct($TB, 'Other Shop Item', 99900, 50000, 9);
$PC = makeProduct($TC, 'Crm Shop Item', 100000, 60000, 20);
foreach ([[$T, $uT], [$TC, $uC]] as [$t, $u]) { useTenant($t, $u); BusinessDayModel::openDay(); }

echo "\n=== A: the address and the switch ===\n";
check('a good address is valid', OrderModel::validSlug('mama-chidi-store') && OrderModel::validSlug('abc') && OrderModel::validSlug('shop2'));
check('too short, capital letters, spaces, double or edge hyphens and symbols are not', !OrderModel::validSlug('ab') && !OrderModel::validSlug('Shop') && !OrderModel::validSlug('my shop') && !OrderModel::validSlug('a--b') && !OrderModel::validSlug('-abc') && !OrderModel::validSlug('abc-') && !OrderModel::validSlug('a/b'));
check('names that are real paths are reserved', !OrderModel::validSlug('admin') && !OrderModel::validSlug('login') && !OrderModel::validSlug('api'));
check('slugify makes a name into an address', OrderModel::slugify("Mama Chidi's  Store!") === 'mama-chidi-s-store');
$r = OrderModel::saveSettings($T, true, '', '');
check('switching on without an address is refused', $r['ok'] === false);
$r = OrderModel::saveSettings($T, true, $slug, 'Open 8 to 8');
check('a business can switch its page on with an address', $r['ok'] === true && (int)Database::fetchValue('SELECT orders_enabled FROM tenants WHERE id=?', [$T]) === 1);
$r = OrderModel::saveSettings($TB, true, $slug, '');
check('the same address cannot be taken twice', $r['ok'] === false && str_contains($r['error'], 'already used'));
check('the page exists for the address while on', OrderModel::pageFor($slug) !== null && OrderModel::pageFor($slug)['open'] === true);
check('an unknown or invalid address is nothing', OrderModel::pageFor('nope-' . $suffix) === null && OrderModel::pageFor('A B') === null);
OrderModel::saveSettings($T, false, $slug, '');
check('switched off, the page is gone (but the address is kept)', OrderModel::pageFor($slug) === null && Database::fetchValue('SELECT order_slug FROM tenants WHERE id=?', [$T]) === $slug);
OrderModel::saveSettings($T, true, $slug, '');
OrderModel::saveSettings($TX, true, "lapsed-{$suffix}", '');
check('a business whose plan has lapsed reads as closed', OrderModel::pageFor("lapsed-{$suffix}")['open'] === false);

echo "\n=== B: taking a request ===\n";
$cat = array_column(OrderModel::catalogue($T), null, 'id');
check('only things in stock are on the page, and only this business', isset($cat[$P1], $cat[$P2]) && !isset($cat[$P3]) && !isset($cat[$PB]));
check('the page data carries no cost price', !array_key_exists('cost_price', $cat[$P1]));
$res = OrderModel::place($T, ['name' => 'Ada Obi', 'phone' => '0803 123 4567', 'note' => 'After 5pm', 'qty' => [$P1 => '3', $P2 => '1']]);
check('a valid request is taken, with a reference and a private token', $res['ok'] === true && preg_match('/^[A-HJ-NP-Z2-9]{6}$/', $res['ref']) === 1 && preg_match('/^[a-f0-9]{32}$/', $res['token']) === 1);
$o = OrderModel::byToken($res['token']);
check('prices and the total come from the database: 3 x 1,200 + 7,500 = 11,100 naira', (int)$o['total_kobo'] === 3 * 120000 + 750000 && count($o['lines']) === 2 && (int)$o['lines'][0]['unit_price_kobo'] === 120000);
check('the phone is stored normalised, the status is new', $o['customer_phone'] === '+2348031234567' && $o['status'] === 'new' && $o['customer_name'] === 'Ada Obi');
check('stock is NOT held by a request', stock($P1) === 50.0 && stock($P2) === 10.0);
check('the token is found only as a token, never by an id', OrderModel::byToken((string)$o['id']) === null && OrderModel::byToken(str_repeat('0', 32)) === null);
foreach ([
    'no name'           => [['name' => ' ', 'phone' => '08031234567', 'qty' => [$P1 => 1]], 'name'],
    'a bad phone'       => [['name' => 'Ada', 'phone' => '12345', 'qty' => [$P1 => 1]], 'Nigerian mobile'],
    'nothing chosen'    => [['name' => 'Ada', 'phone' => '08031234567', 'qty' => [$P1 => 0, $P2 => '']], 'at least one'],
    'more than in stock'=> [['name' => 'Ada', 'phone' => '08031234567', 'qty' => [$P1 => 51]], 'left.'],
    'a sold out item'   => [['name' => 'Ada', 'phone' => '08031234567', 'qty' => [$P3 => 1]], 'no longer available'],
    "another shop's item" => [['name' => 'Ada', 'phone' => '08031234567', 'qty' => [$PB => 1]], 'no longer available'],
    'a silly quantity'  => [['name' => 'Ada', 'phone' => '08031234567', 'qty' => [$P1 => 100000]], 'too large'],
] as $label => [$in, $needle]) {
    $r = OrderModel::place($T, $in);
    check("refused: {$label}", $r['ok'] === false && str_contains($r['error'], $needle), $r['error'] ?? '');
}
check('the client cannot choose the price (an extra price field is ignored)', OrderModel::place($T, ['name' => 'Bola', 'phone' => '08039990001', 'qty' => [$P1 => 1], 'price' => [$P1 => 1]])['ok'] === true
    && (int)Database::fetchValue("SELECT unit_price_kobo FROM order_lines WHERE tenant_id=? ORDER BY id DESC LIMIT 1", [$T]) === 120000);
for ($i = 0; $i < OrderModel::MAX_OPEN_PER_PHONE - 1; $i++) OrderModel::place($T, ['name' => 'Cee', 'phone' => '08037770001', 'qty' => [$P1 => 1]]);
$r = OrderModel::place($T, ['name' => 'Cee', 'phone' => '08037770001', 'qty' => [$P1 => 1]]);
check('one phone can have ' . OrderModel::MAX_OPEN_PER_PHONE . ' orders waiting', $r['ok'] === true);
$r4 = OrderModel::place($T, ['name' => 'Cee', 'phone' => '08037770001', 'qty' => [$P1 => 1]]);
check('the next one from the same phone is refused', $r4['ok'] === false && str_contains($r4['error'], 'already have orders'));
$waiting = (int)Database::fetchValue("SELECT COUNT(*) FROM orders WHERE tenant_id=? AND status IN ('new','confirming')", [$T]);
for ($i = $waiting; $i < OrderModel::MAX_OPEN_PER_TENANT; $i++) {
    Database::query("INSERT INTO orders (tenant_id, ref, token, customer_name, customer_phone, total_kobo) VALUES (?,?,?,?,?,0)", [$T, sprintf('%06d', $i)   /* digits 0 and 1 never occur in real refs, so no clash */, bin2hex(random_bytes(16)), 'Fill', '+23480000' . sprintf('%05d', $i)]);
}
$r = OrderModel::place($T, ['name' => 'Dee', 'phone' => '08036660001', 'qty' => [$P1 => 1]]);
check('a business with ' . OrderModel::MAX_OPEN_PER_TENANT . ' orders waiting takes no more', $r['ok'] === false && str_contains($r['error'], 'a lot of orders'));
Database::query("DELETE FROM orders WHERE tenant_id = ? AND customer_name = 'Fill'", [$T]);
Database::query("DELETE FROM orders WHERE tenant_id = ? AND customer_phone IN ('+2348037770001','+2348039990001')", [$T]);

echo "\n=== C: confirming ===\n";
useTenant($T, $uT);
$orderId = (int)$o['id'];
$c = OrderModel::confirm($orderId, $T, $uT);
check('confirming records one sale', $c['ok'] === true && $c['sale_id'] > 0, $c['error'] ?? '');
$sale = SaleModel::find((int)$c['sale_id']);
check('the sale is for exactly what the customer saw: 11,100 naira, two lines', $sale !== null && (int)$sale['revenue'] === 3 * 120000 + 750000 && count(SaleModel::items((int)$c['sale_id'])) === 2);
check('stock left the shelf: 50-3 and 10-1', stock($P1) === 47.0 && stock($P2) === 9.0);
$o2 = OrderModel::find($orderId, $T);
check('the order is confirmed and points to the sale', $o2['status'] === 'confirmed' && (int)$o2['sale_id'] === (int)$c['sale_id'] && (int)$o2['handled_by'] === $uT);
check('the sale note says which order it came from', str_contains((string)Database::fetchValue('SELECT notes FROM sales WHERE id = ?', [(int)$c['sale_id']]), 'Order ' . $o2['ref']));
$again = OrderModel::confirm($orderId, $T, $uT);
check('pressing confirm again makes no second sale', $again['ok'] === false && (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$T]) === 1 && stock($P1) === 47.0);
check('a confirmed order cannot be cancelled', OrderModel::cancel($orderId, $T, $uT) === false);
check('this business has no customer-sync pointer (switched off)', (int)Database::fetchValue("SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?", [$T]) === 0);

$big = OrderModel::place($T, ['name' => 'Eze', 'phone' => '08035550001', 'qty' => [$P1 => 40]]);
Database::query('UPDATE inventory SET quantity = 5 WHERE product_id = ?', [$P1]);   // stock went elsewhere meanwhile
$bo = OrderModel::byToken($big['token']);
$r = OrderModel::confirm((int)$bo['id'], $T, $uT);
check('if stock ran out meanwhile the sale is refused with a reason', $r['ok'] === false && str_contains($r['error'], 'Insufficient stock'), $r['error'] ?? '');
check('...and the order is back to waiting, untouched', OrderModel::find((int)$bo['id'], $T)['status'] === 'new' && stock($P1) === 5.0);
check('a waiting order can be cancelled; stock unchanged', OrderModel::cancel((int)$bo['id'], $T, $uT) === true && OrderModel::find((int)$bo['id'], $T)['status'] === 'cancelled' && stock($P1) === 5.0);
check('another business cannot confirm or cancel this business order', OrderModel::confirm($orderId, $TB, $uB)['ok'] === false && OrderModel::cancel((int)$bo['id'], $TB, $uB) === false);
check('the waiting count reflects only waiting orders', OrderModel::countNew($T) === 0);

useTenant($TC, $uC);
OrderModel::saveSettings($TC, true, "crm-{$suffix}", '');
$co = OrderModel::place($TC, ['name' => 'Fumi Ade', 'phone' => '08034440001', 'qty' => [$PC => 2]]);
$cc = OrderModel::confirm((int)OrderModel::byToken($co['token'])['id'], $TC, $uC);
check('for a business using Customers, the sale carries the phone and name and gets its pointer in the same step', $cc['ok'] === true
    && Database::fetchValue('SELECT customer_phone FROM sales WHERE id = ?', [(int)$cc['sale_id']]) === '+2348034440001'
    && Database::fetchValue('SELECT customer_name FROM sales WHERE id = ?', [(int)$cc['sale_id']]) === 'Fumi Ade'
    && (int)Database::fetchValue("SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ? AND entity_id = ?", [$TC, (int)$cc['sale_id']]) === 1);

echo "\n=== D: over real HTTP ===\n";
Database::query('UPDATE inventory SET quantity = 50 WHERE product_id = ?', [$P1]);
[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
check('the test server started', $port > 0);
function http(int $port, string $method, string $path, string $jar, array $post = []): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $o = [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar];
    if ($method === 'POST') { $o[CURLOPT_POST] = true; $o[CURLOPT_POSTFIELDS] = http_build_query($post); }
    curl_setopt_array($ch, $o);
    $raw = (string)curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
    $head = substr($raw, 0, $hs);
    return ['status' => $st, 'head' => $head, 'body' => substr($raw, $hs), 'location' => preg_match('/^Location:\s*(.+)$/mi', $head, $m) ? trim($m[1]) : ''];
}
$page = "/order.php?b={$slug}";
$jar = tempnam(sys_get_temp_dir(), 'orjar');
check('an unknown address is a plain 404', http($port, 'GET', '/order.php?b=nothing-here-' . $suffix, $jar)['status'] === 404);
check('no address at all is a 404', http($port, 'GET', '/order.php', $jar)['status'] === 404);
OrderModel::saveSettings($T, false, $slug, '');
check('a business that switched the page off is a 404', http($port, 'GET', $page, $jar)['status'] === 404);
OrderModel::saveSettings($T, true, $slug, 'Open 8 to 8');
$r = http($port, 'GET', $page, $jar);
check('the page opens without signing in and lists the products', $r['status'] === 200 && str_contains($r['body'], 'Peak Milk 400g') && str_contains($r['body'], 'Open 8 to 8') && str_contains($r['body'], 'Indomie Carton'));
check('it shows prices but not cost, not exact stock, nothing from another business', str_contains($r['body'], '1,200') && !str_contains($r['body'], '900.00') && !str_contains($r['body'], 'Sold Out Item') && !str_contains($r['body'], 'Other Shop Item'));
check('the naira sign is drawn, not shown as escaped text', !str_contains($r['body'], '&amp;#8358;') && str_contains($r['body'], '&#8358;1,200'));
check('it is not indexed by search engines and uses no external host', str_contains($r['body'], 'noindex') && !preg_match('#(src|href)="https?://(?!' . preg_quote(parse_url(BASE_URL, PHP_URL_HOST), '#') . ')#', $r['body']));
check('the security headers are on: CSP with a nonce policy, no framing', str_contains($r['head'], 'Content-Security-Policy') && str_contains($r['head'], 'X-Frame-Options: DENY'));
preg_match('/name="csrf_token" value="([a-f0-9]+)"/', $r['body'], $m); $csrf = $m[1] ?? '';
check('the form carries a CSRF token', $csrf !== '');
$good = ['csrf_token' => $csrf, 'name' => 'Http Buyer', 'phone' => '08032220001', 'note' => 'ring me', 'qty' => [$P1 => '2'], 'website' => ''];
check('a post without the CSRF token is refused', http($port, 'POST', $page, $jar, array_merge($good, ['csrf_token' => 'wrong']))['status'] === 403);
$before = (int)Database::fetchValue('SELECT COUNT(*) FROM orders WHERE tenant_id = ?', [$T]);
$r = http($port, 'POST', $page, $jar, array_merge($good, ['website' => 'http://spam.example']));
check('a robot that fills the hidden field gets a friendly page and nothing is stored', $r['status'] === 302 && str_contains($r['location'], 'sent=1') && (int)Database::fetchValue('SELECT COUNT(*) FROM orders WHERE tenant_id = ?', [$T]) === $before);
$r = http($port, 'POST', $page, $jar, array_merge($good, ['phone' => '123']));
check('a bad phone shows the message and keeps what was typed', $r['status'] === 200 && str_contains($r['body'], 'Nigerian mobile') && str_contains($r['body'], 'Http Buyer'));
$r = http($port, 'POST', $page, $jar, $good);
check('a good request redirects to the customer own confirmation page', $r['status'] === 302 && preg_match('/done=([a-f0-9]{32})/', $r['location'], $dm) === 1, $r['location']);
$done = http($port, 'GET', $page . '&done=' . ($dm[1] ?? 'x'), $jar);
$stored = Database::fetchOne('SELECT * FROM orders WHERE token = ?', [$dm[1] ?? 'x']);
check('the confirmation shows the code, the total and says nothing is paid', $done['status'] === 200 && $stored && str_contains($done['body'], $stored['ref']) && str_contains($done['body'], '&#8358;2,400') && !str_contains($done['body'], '&amp;#8358;') && str_contains($done['body'], 'Nothing has been paid'));
$other = http($port, 'GET', "/order.php?b=lapsed-{$suffix}&done=" . ($dm[1] ?? 'x'), $jar);
check("one business's confirmation link does not open on another business's address", $other['status'] === 404 || !str_contains($other['body'], $stored['ref'] ?? '#none'));
check('a guessed token shows no order', !str_contains(http($port, 'GET', $page . '&done=' . str_repeat('a', 32), $jar)['body'], 'Order sent'));
Database::query("INSERT INTO rate_limits (bucket, attempts, window_start) VALUES (?, 10, NOW()) ON DUPLICATE KEY UPDATE attempts = 10, window_start = NOW()", ['order-ip:127.0.0.1']);
$r = http($port, 'POST', $page, $jar, array_merge($good, ['phone' => '08032220002']));
check('the 11th request in an hour from one network is held back', $r['status'] === 200 && str_contains($r['body'], 'Too many orders'));
Database::query("DELETE FROM rate_limits WHERE bucket LIKE 'order-%'");

$jarS = tempnam(sys_get_temp_dir(), 'orjar');
check('the Orders screen needs a sign-in', in_array(http($port, 'GET', '/orders.php', tempnam(sys_get_temp_dir(), 'orjar'))['status'], [301, 302, 303], true));
function loginAs(int $port, string $user, string $jar): void {
    $ch = curl_init("http://127.0.0.1:{$port}/login.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query(['username' => $user, 'password' => 'pw-123456', 'csrf_token' => ims_login_token($port, $jar)]), CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar]);
    curl_exec($ch);
    unset($ch);   // PHP 8: the cookie jar is written when the handle is freed, not by curl_close
}
loginAs($port, 'or_shop', $jarS);
$r = http($port, 'GET', '/orders.php', $jarS);
check('the signed-in owner sees the waiting order and the share link', $r['status'] === 200 && str_contains($r['body'], 'Http Buyer') && str_contains($r['body'], $stored['ref']) && str_contains($r['body'], "order.php?b={$slug}"), "status {$r['status']} http-buyer=" . (int)str_contains($r['body'], 'Http Buyer') . ' ref=' . (int)str_contains($r['body'], (string)$stored['ref']) . ' link=' . (int)str_contains($r['body'], "order.php?b={$slug}"));
$jarB = tempnam(sys_get_temp_dir(), 'orjar');
loginAs($port, 'or_other', $jarB);
check("another business's owner does not see this business's orders", !str_contains(http($port, 'GET', '/orders.php', $jarB)['body'], 'Http Buyer'));
stopTestServer($proc);

echo "
=== Net availability of open orders (RV-24) ===
";
$cat0 = array_column(OrderModel::catalogue($T), 'quantity', 'id');
$open = (float)Database::fetchValue("SELECT COALESCE(SUM(ol.quantity),0) FROM order_lines ol JOIN orders o ON o.id = ol.order_id WHERE ol.product_id = ? AND o.tenant_id = ? AND o.status IN ('new','confirming')", [$P1, $T]);
$stock = (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$P1]);
check('availability shown is stock minus open orders; stock itself is untouched', abs((float)$cat0[$P1] - ($stock - $open)) < 0.0001 && $stock === 50.0, "shown {$cat0[$P1]} stock {$stock} open {$open}");

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
