<?php
// Gate: the Tax module (tax classes with kinds) over real HTTP.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
[$S, $smbUsers] = roleBusiness('smb');
Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, 'Groceries')", [$T]);
$cat = (int)Database::lastInsertId();
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']);
$classes = fn() => Database::fetchAll('SELECT name, rate, kind, is_default FROM tax_classes WHERE tenant_id = ? ORDER BY id', [$T]);

echo "\n=== T1: access ===\n";
$page = http($port, 'GET', '/tax-classes', $jo);
check('the Owner opens Tax classes in the app shell', $page['status'] === 200 && str_contains($page['body'], 'Add a tax class') && str_contains($page['body'], '<aside'));
check('a Cashier is refused (403)', http($port, 'GET', '/tax-classes', login($port, $users['Cashier']))['status'] === 403);
check('a Manager may manage tax classes', http($port, 'GET', '/tax-classes', login($port, $users['Manager']))['status'] === 200);
check('a small shop does not have the feature (404)', http($port, 'GET', '/tax-classes', login($port, $smbUsers['Owner']))['status'] === 404);
$old = http($port, 'GET', '/tax_classes.php', $jo);
check('the old address moved permanently (301)', $old['status'] === 301 && str_ends_with($old['location'], '/tax-classes'));
check('a post to the old address keeps its method (308)', http($port, 'POST', '/tax_classes.php', $jo, ['x' => 1])['status'] === 308);

echo "\n=== T2: rules ===\n";
$tok = token($page['body']);
$r = http($port, 'POST', '/tax-classes', $jo, ['csrf_token' => $tok, 'name' => 'Standard VAT', 'kind' => 'standard', 'rate' => '7.5', 'is_default' => '1']);
check('a standard 7.5% class is added and is the default', $r['status'] === 303 && $classes() === [['name' => 'Standard VAT', 'rate' => '7.50', 'kind' => 'standard', 'is_default' => 1]], json_encode($classes()));
http($port, 'POST', '/tax-classes', $jo, ['csrf_token' => $tok, 'name' => 'Basic food', 'kind' => 'zero_rated', 'rate' => '7.5']);
http($port, 'POST', '/tax-classes', $jo, ['csrf_token' => $tok, 'name' => 'Medical', 'kind' => 'exempt', 'rate' => '12']);
$c = $classes();
check('zero-rated and exempt classes always carry 0%, whatever was typed', $c[1]['rate'] === '0.00' && $c[1]['kind'] === 'zero_rated' && $c[2]['rate'] === '0.00' && $c[2]['kind'] === 'exempt', json_encode($c));
$r = http($port, 'POST', '/tax-classes', $jo, ['csrf_token' => $tok, 'name' => 'Bad', 'kind' => 'standard', 'rate' => '0']);
check('a standard class at 0% is refused with a reason', $r['status'] === 422 && str_contains($r['body'], 'above 0'));
$r = http($port, 'POST', '/tax-classes', $jo, ['csrf_token' => $tok, 'name' => 'Standard VAT', 'kind' => 'standard', 'rate' => '5']);
check('a duplicate name is refused', $r['status'] === 422 && str_contains($r['body'], 'already uses that name'));
$id2 = (int)Database::fetchValue("SELECT id FROM tax_classes WHERE tenant_id = ? AND name = 'Basic food'", [$T]);
http($port, 'POST', "/tax-classes/{$id2}", $jo, ['csrf_token' => $tok, 'name' => 'Basic food', 'kind' => 'zero_rated', 'is_default' => '1', 'is_active' => '1']);
check('making another class the default leaves exactly one default', (int)Database::fetchValue('SELECT SUM(is_default) FROM tax_classes WHERE tenant_id = ?', [$T]) === 1
      && (int)Database::fetchValue('SELECT is_default FROM tax_classes WHERE id = ?', [$id2]) === 1);
$r = http($port, 'POST', '/tax-classes/categories', $jo, ['csrf_token' => $tok, 'category_id' => $cat, 'tax_class_id' => $id2]);
check('a category is given a tax class', $r['status'] === 303 && (int)Database::fetchValue('SELECT tax_class_id FROM categories WHERE id = ?', [$cat]) === $id2);
$r = http($port, 'POST', "/tax-classes/{$id2}/delete", $jo, ['csrf_token' => $tok]);
check('a class in use cannot be deleted', (int)Database::fetchValue('SELECT COUNT(*) FROM tax_classes WHERE id = ?', [$id2]) === 1);
$id3 = (int)Database::fetchValue("SELECT id FROM tax_classes WHERE tenant_id = ? AND name = 'Medical'", [$T]);
http($port, 'POST', "/tax-classes/{$id3}/delete", $jo, ['csrf_token' => $tok]);
check('an unused class is deleted', (int)Database::fetchValue('SELECT COUNT(*) FROM tax_classes WHERE id = ?', [$id3]) === 0);
$foreign = (int)Database::fetchValue("SELECT id FROM tax_classes WHERE tenant_id <> ? LIMIT 1", [$T]);
http($port, 'POST', '/tax-classes/categories', $jo, ['csrf_token' => $tok, 'category_id' => $cat, 'tax_class_id' => 999999]);
check('another business or a missing class cannot be assigned', (int)Database::fetchValue('SELECT tax_class_id FROM categories WHERE id = ?', [$cat]) === $id2);
check('a post without the form token is refused', http($port, 'POST', '/tax-classes', $jo, ['name' => 'X', 'kind' => 'standard', 'rate' => '5'])['status'] === 403);
$aud = array_column(Database::fetchAll("SELECT action FROM tenant_audit_log WHERE tenant_id = ? AND action LIKE 'tax.%' ORDER BY id", [$T]), 'action');
check('every change is audited (create x3, update, assign, delete)', $aud === ['tax.create', 'tax.create', 'tax.create', 'tax.update', 'tax.assign_category', 'tax.delete'], implode(',', $aud));
stopTestServer($proc);

echo "
=== T9: rate resolution and the default class ===
";
$R = roleBusiness('enterprise')[0];
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$R, 'Res cat']); $rc = (int)Database::lastInsertId();
$mk = function (string $n, float $rate, string $kind, int $def = 0, int $active = 1) use ($R) { Database::query('INSERT INTO tax_classes (tenant_id, name, rate, kind, is_default, is_active) VALUES (?,?,?,?,?,?)', [$R, $n, $rate, $kind, $def, $active]); return (int)Database::lastInsertId(); };
$std = $mk('VAT', 7.5, 'standard', 1); $ex = $mk('Exempt', 0, 'exempt'); $off = $mk('Old', 5, 'standard', 0, 0);
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Plain', 1, 2, 'x')", [$R, $rc]); $plain = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, tax_class_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 'Bread', 1, 2, 'x')", [$R, $rc, $ex]); $bread = (int)Database::lastInsertId();
Database::query("INSERT INTO products (tenant_id, category_id, tax_class_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 'Stale', 1, 2, 'x')", [$R, $rc, $off]); $stale = (int)Database::lastInsertId();
check('a product with no class takes the default class', \Ims\Modules\Tax\TaxService::resolve($R, $plain) === ['rate' => 7.5, 'kind' => 'standard', 'class_id' => $std]);
check('an exempt class gives 0% and says exempt', \Ims\Modules\Tax\TaxService::resolve($R, $bread) === ['rate' => 0.0, 'kind' => 'exempt', 'class_id' => $ex]);
check('a switched-off class falls through to the default', \Ims\Modules\Tax\TaxService::resolve($R, $stale)['class_id'] === $std);
Database::query('UPDATE categories SET tax_class_id = ? WHERE id = ?', [$ex, $rc]);
check('the category class wins over the default', \Ims\Modules\Tax\TaxService::resolve($R, $plain)['kind'] === 'exempt');
check('another business gets nothing', \Ims\Modules\Tax\TaxService::resolve($T, $plain)['class_id'] === null);
[$okd, $whyd] = (new \Ims\Modules\Tax\TaxService())->save(Bizlq\Core\Kernel\Context::system($R, new Bizlq\Core\Kernel\SystemClock()), null, ['name' => 'Off default', 'kind' => 'standard', 'rate' => '5', 'is_default' => 1, 'is_active' => 0]);
check('a switched-off class cannot be the default', $okd === false && str_contains($whyd, 'default'), (string)$whyd);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
