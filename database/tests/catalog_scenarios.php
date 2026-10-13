<?php
// Gate: the Catalog module (products, categories) over real HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function upload(int $port, string $path, string $jar, array $post, string $file, string $mime): array
{
    $post['image'] = new CURLFile($file, $mime, basename($file));
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $post, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 30]);
    curl_exec($ch); $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE); unset($ch);
    return ['status' => $st];
}
[$T, $users] = roleBusiness('enterprise');
[$X, $otherUsers] = roleBusiness('enterprise');
$made = [];
register_shutdown_function(function () use (&$made) { foreach ($made as $f) @unlink($f); });
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Drinks']);
$catA = (int)Database::lastInsertId();
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$X, 'Theirs']);
$catX = (int)Database::lastInsertId();
$pid = fn(string $name) => (int)Database::fetchValue('SELECT id FROM products WHERE tenant_id = ? AND name = ? ORDER BY id DESC LIMIT 1', [$T, $name]);

[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']); $jm = login($port, $users['Manager']); $jc = login($port, $users['Cashier']);
$page = http($port, 'GET', '/products/new', $jm);
$tm = token($page['body']);
$to = token(http($port, 'GET', '/products', $jo)['body']);

echo "\n=== C1: add and list ===\n";
check('a Manager opens the add form', $page['status'] === 200 && str_contains($page['body'], 'Opening stock'));
$r = http($port, 'POST', '/products', $jm, ['csrf_token' => $tm, 'name' => 'Malt 33cl', 'category_id' => $catA, 'selling_price' => '500', 'cost_price' => '350', 'unit' => 'bottle', 'reorder_level' => '6', 'initial_quantity' => '24']);
$malt = $pid('Malt 33cl');
check('a product is added (303) with prices in kobo', $r['status'] === 303 && Database::fetchOne('SELECT selling_price, cost_price FROM products WHERE id = ?', [$malt]) === ['selling_price' => 50000, 'cost_price' => 35000]);
$mv = Database::fetchOne("SELECT movement_type AS type, quantity, created_by FROM stock_movements WHERE product_id = ? AND tenant_id = ?", [$malt, $T]);
check('opening stock goes through the ledger, signed by the user', $mv !== null && (int)$mv['created_by'] === (int)Database::fetchValue('SELECT id FROM users WHERE username = ?', [$users['Manager']]) && $mv['type'] === 'adjustment' && (float)$mv['quantity'] === 24.0 && (float)Database::fetchValue('SELECT quantity FROM inventory WHERE product_id = ?', [$malt]) === 24.0);
$r = http($port, 'POST', '/products', $jm, ['csrf_token' => $tm, 'name' => '', 'category_id' => $catX, 'selling_price' => '-1', 'cost_price' => 'abc', 'unit' => 'x']);
check('bad input is refused (422) with field errors, nothing saved', $r['status'] === 422 && str_contains($r['body'], 'Nothing was saved') && str_contains($r['body'], 'Choose one of your categories') && (int)Database::fetchValue('SELECT COUNT(*) FROM products WHERE tenant_id = ?', [$T]) === 1);
Database::query('INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 100, 200, ?)', [$T, $catA, 'Orphan', 'pieces']);
$orphan = (int)Database::lastInsertId();
Database::query('UPDATE products SET category_id = ? WHERE id = ?', [$catX, $orphan]);
$list = http($port, 'GET', '/products', $jo);
check('the Owner sees cost and margin; a product pointing at a foreign category shows Uncategorised', $list['status'] === 200 && str_contains($list['body'], 'Margin') && str_contains($list['body'], '30.0%') && str_contains($list['body'], 'Uncategorised'));
$cl = http($port, 'GET', '/products', $jc);
check('a Cashier sees products but no cost or margin', $cl['status'] === 200 && str_contains($cl['body'], 'Malt 33cl') && !str_contains($cl['body'], '₦350.00') && !str_contains($cl['body'], 'Margin') && !str_contains($cl['body'], 'Add product'));
check('search finds by name; a % is literal', str_contains(http($port, 'GET', '/products?search=malt', $jo)['body'], 'Malt 33cl') && !str_contains(http($port, 'GET', '/products?search=%25', $jo)['body'], 'Malt 33cl'));
check('a sort key outside the list falls back safely', http($port, 'GET', '/products?sort=1;DROP&dir=x', $jo)['status'] === 200);
check('another business cannot see these products', !str_contains(http($port, 'GET', '/products', login($port, $otherUsers['Owner']))['body'], 'Malt 33cl'));

echo "\n=== C2: who may change what ===\n";
check('a Cashier is refused the add form (403)', http($port, 'GET', '/products/new', $jc)['status'] === 403);
$tc = token($cl['body']);
check('a Cashier POST is refused (403)', http($port, 'POST', "/products/{$malt}", $jc, ['csrf_token' => $tc, 'name' => 'Hacked', 'category_id' => $catA, 'selling_price' => '1', 'unit' => 'x'])['status'] === 403 && Database::fetchValue('SELECT name FROM products WHERE id = ?', [$malt]) === 'Malt 33cl');
$mgrRole = (int)Database::fetchValue("SELECT id FROM roles WHERE tenant_id = ? AND name = 'Manager'", [$T]);
Database::query("DELETE rp FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ? AND p.`key` = 'prices.manage'", [$mgrRole]);
$jm2 = login($port, $users['Manager']);
$t2 = token(http($port, 'GET', "/products/{$malt}/edit", $jm2)['body']);
$r = http($port, 'POST', "/products/{$malt}", $jm2, ['csrf_token' => $t2, 'name' => 'Malt 33cl', 'category_id' => $catA, 'selling_price' => '450', 'cost_price' => '350', 'unit' => 'bottle', 'reorder_level' => '6']);
check('without prices.manage a price change is refused', $r['status'] === 422 && str_contains($r['body'], 'You may not change selling prices') && (int)Database::fetchValue('SELECT selling_price FROM products WHERE id = ?', [$malt]) === 50000);
$r = http($port, 'POST', "/products/{$malt}", $jm2, ['csrf_token' => $t2, 'name' => 'Malt 33cl (can)', 'category_id' => $catA, 'selling_price' => '500.00', 'cost_price' => '350', 'unit' => 'can', 'reorder_level' => '6']);
check('...but the same user may rename at the same price', $r['status'] === 303 && Database::fetchValue('SELECT name FROM products WHERE id = ?', [$malt]) === 'Malt 33cl (can)');
$r = http($port, 'POST', "/products/{$malt}", $jo, ['csrf_token' => $to, 'name' => 'Malt 33cl', 'category_id' => $catA, 'selling_price' => '550', 'cost_price' => '360', 'unit' => 'bottle', 'reorder_level' => '6']);
check('the Owner changes the price', $r['status'] === 303 && Database::fetchOne('SELECT selling_price, cost_price FROM products WHERE id = ?', [$malt]) === ['selling_price' => 55000, 'cost_price' => 36000]);
$r = http($port, 'POST', "/products/{$malt}", $jo, ['csrf_token' => $to, 'name' => 'Malt 33cl', 'category_id' => $catX, 'selling_price' => '550', 'cost_price' => '360', 'unit' => 'bottle']);
check('another business\'s category is refused', $r['status'] === 422 && (int)Database::fetchValue('SELECT category_id FROM products WHERE id = ?', [$malt]) === $catA);
check('editing another business\'s product is a 404', http($port, 'GET', "/products/{$malt}/edit", login($port, $otherUsers['Owner']))['status'] === 404);

echo "\n=== C3: CSV export ===\n";
$co = http($port, 'GET', '/products/export', $jo);
check('the Owner\'s CSV has cost, margin and stock value', $co['status'] === 200 && str_contains($co['head'], 'text/csv') && str_contains($co['body'], 'Cost price') && str_contains($co['body'], 'Stock value') && str_contains($co['body'], '8640.00'));
$cc = http($port, 'GET', '/products/export', $jc);
check('a Cashier\'s CSV has no cost columns', $cc['status'] === 200 && str_contains($cc['body'], 'Malt 33cl') && !str_contains($cc['body'], 'Cost price') && !str_contains($cc['body'], '360.00'));

echo "\n=== C4: photo upload ===\n";
$png = sys_get_temp_dir() . '/cat_' . uniqid() . '.png'; $im = imagecreatetruecolor(20, 20); imagepng($im, $png); $made[] = $png;
$fake = sys_get_temp_dir() . '/cat_' . uniqid() . '.png'; file_put_contents($fake, '<?php echo 1;'); $made[] = $fake;
$r = upload($port, "/products/{$malt}", $jo, ['csrf_token' => $to, 'name' => 'Malt 33cl', 'category_id' => $catA, 'selling_price' => '550', 'cost_price' => '360', 'unit' => 'bottle'], $fake, 'image/png');
check('a script dressed as a PNG is refused', $r['status'] === 422 && Database::fetchValue('SELECT image_path FROM products WHERE id = ?', [$malt]) === null);
$r = upload($port, "/products/{$malt}", $jo, ['csrf_token' => $to, 'name' => 'Malt 33cl', 'category_id' => $catA, 'selling_price' => '550', 'cost_price' => '360', 'unit' => 'bottle'], $png, 'image/png');
$img = (string)Database::fetchValue('SELECT image_path FROM products WHERE id = ?', [$malt]);
if ($img !== '') $made[] = PUBLIC_PATH . '/' . $img;
check('a real image is stored under uploads/', $r['status'] === 303 && str_starts_with($img, 'uploads/') && is_file(PUBLIC_PATH . '/' . $img));

echo "\n=== C5: categories ===\n";
$cp = http($port, 'GET', '/categories', $jc);
check('a Cashier sees categories, cannot add', $cp['status'] === 200 && str_contains($cp['body'], 'Drinks') && !str_contains($cp['body'], 'Add a category'));
check('a Cashier POST to categories is refused (403)', http($port, 'POST', '/categories', $jc, ['csrf_token' => $tc, 'name' => 'Nope'])['status'] === 403);
http($port, 'POST', '/categories', $jo, ['csrf_token' => $to, 'name' => 'Snacks', 'description' => '']);
$snacks = (int)Database::fetchValue("SELECT id FROM categories WHERE tenant_id = ? AND name = 'Snacks'", [$T]);
check('the Owner adds a category', $snacks > 0);
check('a duplicate name is refused (422)', http($port, 'POST', '/categories', $jo, ['csrf_token' => $to, 'name' => 'Snacks'])['status'] === 422);
http($port, 'POST', "/categories/{$catA}/delete", $jo, ['csrf_token' => $to]);
check('a category with products is kept', (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE id = ?', [$catA]) === 1);
Database::query('INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, is_deleted) VALUES (?, ?, ?, 1, 2, ?, 1)', [$T, $snacks, 'Gone chips', 'pack']);
http($port, 'POST', "/categories/{$snacks}/delete", $jo, ['csrf_token' => $to]);
check('a category only removed products point at is kept for history', (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE id = ?', [$snacks]) === 1);
http($port, 'POST', '/categories', $jo, ['csrf_token' => $to, 'name' => 'Empty']);
$empty = (int)Database::fetchValue("SELECT id FROM categories WHERE tenant_id = ? AND name = 'Empty'", [$T]);
$r = http($port, 'POST', "/categories/{$empty}/delete", $jo, ['csrf_token' => $to]);
check('an empty category is deleted', $r['status'] === 303 && (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE id = ?', [$empty]) === 0);
check('another business\'s category cannot be renamed', http($port, 'POST', "/categories/{$catX}", $jo, ['csrf_token' => $to, 'name' => 'Mine now'])['status'] === 422 && Database::fetchValue('SELECT name FROM categories WHERE id = ?', [$catX]) === 'Theirs');

echo "\n=== C6: remove, audit, old addresses ===\n";
$r = http($port, 'POST', "/products/{$malt}/delete", $jo, ['csrf_token' => $to]);
check('removing a product is a soft delete', $r['status'] === 303 && (int)Database::fetchValue('SELECT is_deleted FROM products WHERE id = ?', [$malt]) === 1 && (int)Database::fetchValue('SELECT COUNT(*) FROM stock_movements WHERE product_id = ?', [$malt]) === 1);
$aud = array_column(Database::fetchAll("SELECT action FROM tenant_audit_log WHERE tenant_id = ? AND (action LIKE 'product.%' OR action LIKE 'category.%') ORDER BY id", [$T]), 'action');
check('every change is audited', $aud === ['product.create', 'product.update', 'product.update', 'product.update', 'category.create', 'category.create', 'category.delete', 'product.delete'], implode(',', $aud));
$moves = [
    ['GET', '/products.php', 301, '/products'], ['GET', '/products.php?action=create', 301, '/products/new'],
    ['GET', '/products.php?action=edit&id=7', 301, '/products/7/edit'], ['GET', '/products.php?search=malt&page=2', 301, '/products?search=malt&page=2'],
    ['GET', '/products.php?export=csv&category_id=3', 301, '/products/export?category_id=3'], ['POST', '/products.php', 308, '/products'],
    ['GET', '/categories.php', 301, '/categories'],
];
$bad = [];
foreach ($moves as [$m, $from, $code, $to2]) { $x = http($port, $m, $from, $jo, $m === 'POST' ? ['action' => 'delete', 'id' => '9'] : []); $want = $m === 'POST' ? '/products/9/delete' : $to2; if ($x['status'] !== $code || !str_ends_with($x['location'], $want)) $bad[] = "{$from} => {$x['status']} {$x['location']}"; }
check('old addresses move to the new ones, actions translated', !$bad, implode('; ', $bad));
echo "
=== C7: review fixes ===
";
check('a non-numeric id is a 404 (/products/4abc/edit)', http($port, 'GET', '/products/' . $orphan . 'abc/edit', $jo)['status'] === 404);
Database::query("INSERT INTO tax_classes (tenant_id, name, rate, kind, is_active) VALUES (?, 'Retired VAT', 5, 'standard', 1)", [$T]);
$retired = (int)Database::lastInsertId();
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Taxed']); $taxedCat = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, tax_class_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 'Taxed item', 100, 200, 'x')", [$T, $taxedCat, $retired]);
$taxed = (int)Database::lastInsertId();
Database::query('UPDATE tax_classes SET is_active = 0 WHERE id = ?', [$retired]);
$form = http($port, 'GET', "/products/{$taxed}/edit", $jo)['body'];
check('the edit form still lists a switched-off class the product uses', str_contains($form, 'Retired VAT'));
http($port, 'POST', "/products/{$taxed}", $jo, ['csrf_token' => $to, 'name' => 'Taxed item', 'category_id' => $taxedCat, 'selling_price' => '2', 'cost_price' => '1', 'unit' => 'x']);
check('saving without the field keeps the switched-off class', (int)Database::fetchValue('SELECT tax_class_id FROM products WHERE id = ?', [$taxed]) === $retired);
try { Database::query("INSERT INTO product_uoms (tenant_id, product_id, name, factor) VALUES (?, ?, 'Half', 1)", [$T, $taxed]); $uomIn = true; } catch (PDOException) { $uomIn = false; }
check('the database refuses a unit factor below 2', !$uomIn);
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
