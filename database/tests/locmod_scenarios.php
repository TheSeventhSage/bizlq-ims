<?php
// Gate: the Locations module over real HTTP, and one Main per business.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_http.php';

use Ims\Modules\Locations\LocationService;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
[$T, $users] = roleBusiness('enterprise');
[$S, $smbUsers] = roleBusiness('smb');
register_shutdown_function(function () use ($T) {
    foreach (['stock_transfers', 'stock_by_location', 'user_locations'] as $tbl) { try { Database::query("DELETE FROM `{$tbl}` WHERE tenant_id = ?", [$T]); } catch (Throwable) {} }
});

echo "\n=== L1: one Main per business ===\n";
$m1 = LocationService::ensureMain($T); $m2 = LocationService::ensureMain($T);
check('ensureMain creates one Main location and is safe to repeat', $m1 === $m2 && (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE tenant_id = ? AND is_main = 1', [$T]) === 1);
$noMain = (int)Database::fetchValue('SELECT COUNT(*) FROM tenants t LEFT JOIN locations l ON l.tenant_id = t.id AND l.is_main = 1 WHERE l.id IS NULL AND t.business_name NOT LIKE ?', ['__%']);
check('after migration 039 every business in the test database has a Main location', $noMain === 0, "{$noMain} without");
$src = (string)file_get_contents(__DIR__ . '/../../src/Modules/Platform/Http/AuthPages.php');
check('registration creates the Main location for a new business', str_contains($src, 'LocationService::ensureMain($tenantId)'));

echo "\n=== L2: page and rules ===\n";
[$proc, $port] = startTestServer();
$jo = login($port, $users['Owner']);
$page = http($port, 'GET', '/locations', $jo);
check('the Owner opens Locations; Main is listed', $page['status'] === 200 && str_contains($page['body'], 'Add a location') && str_contains($page['body'], '>Main<'));
check('a Cashier is refused (403)', http($port, 'GET', '/locations', login($port, $users['Cashier']))['status'] === 403);
check('a small shop does not have the feature (404)', http($port, 'GET', '/locations', login($port, $smbUsers['Owner']))['status'] === 404);
$old = http($port, 'GET', '/locations.php', $jo);
check('the old address moved permanently (301)', $old['status'] === 301 && str_ends_with($old['location'], '/locations'));
$tok = token($page['body']);
$r = http($port, 'POST', '/locations', $jo, ['csrf_token' => $tok, 'name' => 'Ikeja branch', 'address' => '12 Allen Ave']);
$ik = (int)Database::fetchValue("SELECT id FROM locations WHERE tenant_id = ? AND name = 'Ikeja branch'", [$T]);
check('a location is added', $r['status'] === 303 && $ik > 0);
check('a duplicate name is refused', http($port, 'POST', '/locations', $jo, ['csrf_token' => $tok, 'name' => 'Ikeja branch'])['status'] === 422);
http($port, 'POST', "/locations/{$m1}", $jo, ['csrf_token' => $tok, 'name' => 'Head office', 'address' => '']);
check('the Main location can be renamed but never switched off', Database::fetchOne('SELECT name, is_active FROM locations WHERE id = ?', [$m1]) === ['name' => 'Head office', 'is_active' => 1]);
http($port, 'POST', "/locations/{$m1}/delete", $jo, ['csrf_token' => $tok]);
check('the Main location cannot be deleted', (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ?', [$m1]) === 1);
Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, 'Loc probe cat']);
$catId = (int)Database::lastInsertId();
Database::query('INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, ?, 100, 200, ?)', [$T, $catId, 'Loc probe', 'pieces']);
$pid = (int)Database::lastInsertId();
Database::query('INSERT INTO stock_by_location (tenant_id, location_id, product_id, quantity) VALUES (?, ?, ?, 3)', [$T, $ik, $pid]);
http($port, 'POST', "/locations/{$ik}/delete", $jo, ['csrf_token' => $tok]);
check('a location holding stock cannot be deleted', (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ?', [$ik]) === 1);
Database::query('UPDATE stock_by_location SET quantity = 0 WHERE location_id = ?', [$ik]);
Database::query("INSERT INTO stock_transfers (tenant_id, product_id, from_location_id, to_location_id, quantity, status) VALUES (?, ?, ?, ?, 1, 'received')", [$T, $pid, $m1, $ik]);
http($port, 'POST', "/locations/{$ik}/delete", $jo, ['csrf_token' => $tok]);
check('a location with transfer history cannot be deleted (switch it off instead)', (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ?', [$ik]) === 1);
http($port, 'POST', "/locations/{$ik}", $jo, ['csrf_token' => $tok, 'name' => 'Ikeja branch', 'address' => '']);
check('a branch can be switched off', (int)Database::fetchValue('SELECT is_active FROM locations WHERE id = ?', [$ik]) === 0);
http($port, 'POST', '/locations', $jo, ['csrf_token' => $tok, 'name' => 'Pop-up']);
$pop = (int)Database::fetchValue("SELECT id FROM locations WHERE tenant_id = ? AND name = 'Pop-up'", [$T]);
$r = http($port, 'POST', "/locations/{$pop}/delete", $jo, ['csrf_token' => $tok]);
check('an unused location is deleted', $r['status'] === 303 && (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ?', [$pop]) === 0);
$aud = array_column(Database::fetchAll("SELECT action FROM tenant_audit_log WHERE tenant_id = ? AND action LIKE 'location.%' ORDER BY id", [$T]), 'action');
check('changes are audited', $aud === ['location.create', 'location.update', 'location.update', 'location.create', 'location.delete'], implode(',', $aud));
http($port, 'POST', '/locations', $jo, ['csrf_token' => $tok, 'name' => 'Mixed']);
$mix = (int)Database::fetchValue("SELECT id FROM locations WHERE tenant_id = ? AND name = 'Mixed'", [$T]);
Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit) VALUES (?, ?, 'Loc probe 2', 1, 2, 'x')", [$T, $catId]);
$pid2 = (int)Database::lastInsertId();
Database::query('INSERT INTO stock_by_location (tenant_id, location_id, product_id, quantity) VALUES (?, ?, ?, 5), (?, ?, ?, -5)', [$T, $mix, $pid, $T, $mix, $pid2]);
http($port, 'POST', "/locations/{$mix}/delete", $jo, ['csrf_token' => $tok]);
check('stock that sums to zero (+5 and -5) still blocks a delete', (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ?', [$mix]) === 1);
Database::query('DELETE FROM stock_by_location WHERE location_id = ?', [$mix]);
Database::query("INSERT INTO stock_movements (tenant_id, product_id, location_id, movement_type, quantity, notes) VALUES (?, ?, ?, 'adjustment', 1, 'history')", [$T, $pid, $mix]);
http($port, 'POST', "/locations/{$mix}/delete", $jo, ['csrf_token' => $tok]);
check('a location with stock history cannot be deleted', (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE id = ?', [$mix]) === 1);
check('an old delete form post goes to the delete route (308)', str_ends_with(http($port, 'POST', '/locations.php', $jo, ['csrf_token' => $tok, 'action' => 'delete', 'id' => $mix])['location'], "/locations/{$mix}/delete"));
stopTestServer($proc);

echo "
=== L3: the database keeps one Main ===
";
try { Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Second main', 1, 1)", [$T]); $two = true; } catch (PDOException) { $two = false; }
check('a second Main location is refused by the database', !$two);
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source) VALUES (?, ?, 'pro', 'override')", ['__LOC__ ' . uniqid(), uniqid() . '@loc.test']);
$B = (int)Database::lastInsertId();
Database::query("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Main', 0, 1)", [$B]);
$keep = (int)Database::lastInsertId();
check('a business with a plain "Main" location gets it promoted, no crash', LocationService::ensureMain($B) === $keep && (int)Database::fetchValue('SELECT is_main FROM locations WHERE id = ?', [$keep]) === 1);
Database::query('DELETE FROM locations WHERE tenant_id = ?', [$B]); Database::query('DELETE FROM tenants WHERE id = ?', [$B]);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
