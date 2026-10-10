<?php
// Plan RBA and TEN: what each role can really do on the server, and isolation between businesses.
require __DIR__ . '/_plan.php';

$T = planTenant('rba', 'enterprise');
$ownerId = planUser($T, 'pl_owner');
$roles = RoleModel::ensureSystemRoles($T);
Database::query('UPDATE users SET role_id=? WHERE id=?', [$roles['Owner'], $ownerId]);
$cashier = planUser($T, 'pl_cashier', 'member', $roles['Cashier']);
$acct    = planUser($T, 'pl_acct', 'member', $roles['Accountant']);
asTenant($T, $ownerId);
Database::query("UPDATE tenants SET operating_mode = 'daily' WHERE id = ?", [$T]);
BusinessDayModel::openDay();
$pOwn = planProduct($T, 'Owner Probe', 10000, 5000, 100);
$pCas = planProduct($T, 'Cashier Probe', 10000, 5000, 100);
$cat  = (int)Database::fetchValue('SELECT category_id FROM products WHERE id = ?', [$pCas]);
$saleOwn = SaleModel::create(date('Y-m-d'), [['product_id' => $pOwn, 'quantity' => 1, 'unit_price' => 10000]])['sale_id'];
$saleCas = SaleModel::create(date('Y-m-d'), [['product_id' => $pCas, 'quantity' => 1, 'unit_price' => 10000]])['sale_id'];

[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
echo "\n=== RBA: each action by the Owner (control), then by a Cashier ===\n";
tcase('RBA-00', 'test server started', $port > 0);
$jo = newJar(); loginAs($port, 'pl_owner', $jo);
$jc = newJar(); loginAs($port, 'pl_cashier', $jc);
$ja = newJar(); loginAs($port, 'pl_acct', $ja);
$tok = fn($jar) => csrfFrom($port, '/security.php', $jar);
$to = $tok($jo); $tc = $tok($jc); $ta = $tok($ja);
tcase('RBA-00b', 'all three users signed in and got a form token', $to !== '' && $tc !== '' && $ta !== '');

$status = fn($id) => Database::fetchValue('SELECT status FROM sales WHERE id = ?', [$id]);
http($port, 'POST', '/sales.php', $jo, ['csrf_token' => $to, 'action' => 'void', 'sale_id' => $saleOwn]);
$ctrl = $status($saleOwn) === 'cancelled';
http($port, 'POST', '/sales.php', $jc, ['csrf_token' => $tc, 'action' => 'void', 'sale_id' => $saleCas]);
tcase('RBA-02a', 'a Cashier cannot void a sale (no sales.void)', $ctrl ? $status($saleCas) === 'completed' : null, $ctrl ? 'sale status after cashier post: ' . $status($saleCas) : 'owner control failed', 'RV-01');

$price = fn($id) => (int)Database::fetchValue('SELECT selling_price FROM products WHERE id = ?', [$id]);
$upd = fn($id, $tokn, $jar) => http($port, 'POST', '/products.php', $jar, ['csrf_token' => $tokn, 'action' => 'update', 'id' => $id, 'category_id' => $cat, 'name' => 'Probe ' . $id, 'cost_price' => '50', 'selling_price' => '1', 'unit' => 'pieces', 'reorder_level' => 0]);
$upd($pOwn, $to, $jo); $ctrl = $price($pOwn) === 100;
$upd($pCas, $tc, $jc);
tcase('RBA-02b', 'a Cashier cannot change a selling price (no products.manage)', $ctrl ? $price($pCas) === 10000 : null, $ctrl ? 'price after cashier post: ' . $price($pCas) . ' kobo' : 'owner control failed (price ' . $price($pOwn) . ')', 'RV-01');

$deleted = fn($id) => (int)Database::fetchValue('SELECT is_deleted FROM products WHERE id = ?', [$id]) === 1;
$pDelO = planProduct($T, 'Delete Probe O', 100, 50, 1); $pDelC = planProduct($T, 'Delete Probe C', 100, 50, 1);
http($port, 'POST', '/products.php', $jo, ['csrf_token' => $to, 'action' => 'delete', 'id' => $pDelO]); $ctrl = $deleted($pDelO);
http($port, 'POST', '/products.php', $jc, ['csrf_token' => $tc, 'action' => 'delete', 'id' => $pDelC]);
tcase('RBA-02c', 'a Cashier cannot delete a product', $ctrl ? !$deleted($pDelC) : null, $ctrl ? '' : 'owner control failed', 'RV-01');

$before = onHand($pCas); $ownBefore = onHand($pOwn);
http($port, 'POST', '/inventory.php', $jo, ['csrf_token' => $to, 'product_id' => $pOwn, 'delta' => '5', 'note' => 'control']); $ctrl = abs(onHand($pOwn) - ($ownBefore + 5)) < 0.001;
http($port, 'POST', '/inventory.php', $jc, ['csrf_token' => $tc, 'product_id' => $pCas, 'delta' => '-50', 'note' => 'cashier takes 50']);
tcase('RBA-02d', 'a Cashier cannot adjust stock (no inventory.manage)', $ctrl ? abs(onHand($pCas) - $before) < 0.001 : null, $ctrl ? 'on hand ' . $before . ' -> ' . onHand($pCas) : 'owner control failed (' . onHand($pOwn) . ')', 'RV-01');

$exp = fn() => (int)Database::fetchValue('SELECT COUNT(*) FROM expenses WHERE tenant_id = ?', [$T]);
$e0 = $exp();
http($port, 'POST', '/expenses.php', $jo, ['csrf_token' => $to, 'action' => 'create', 'category' => 'Transport', 'amount' => '500', 'expense_date' => date('Y-m-d'), 'description' => 'control']); $ctrl = $exp() === $e0 + 1;
http($port, 'POST', '/expenses.php', $jc, ['csrf_token' => $tc, 'action' => 'create', 'category' => 'Transport', 'amount' => '9000', 'expense_date' => date('Y-m-d'), 'description' => 'cashier']);
tcase('RBA-02e', 'a Cashier cannot record an expense (no expenses.manage)', $ctrl ? $exp() === $e0 + 1 : null, $ctrl ? 'expenses now ' . $exp() : 'owner control failed', 'RV-01');

$cats = fn() => (int)Database::fetchValue('SELECT COUNT(*) FROM categories WHERE tenant_id = ?', [$T]);
$c0 = $cats();
http($port, 'POST', '/categories.php', $jo, ['csrf_token' => $to, 'action' => 'create', 'name' => 'Owner Cat', 'description' => '']); $ctrl = $cats() === $c0 + 1;
http($port, 'POST', '/categories.php', $jc, ['csrf_token' => $tc, 'action' => 'create', 'name' => 'Cashier Cat', 'description' => '']);
tcase('RBA-02f', 'a Cashier cannot create a category', $ctrl ? $cats() === $c0 + 1 : null, $ctrl ? 'categories now ' . $cats() : 'owner control failed', 'RV-01');

foreach (['financial.php' => 'Net profit', 'reports.php' => 'Profit', 'analytics.php' => 'Top', 'product_lifecycle.php' => 'lifecycle'] as $page => $needle) {
    $r = http($port, 'GET', '/' . $page, $jc);
    $shown = $r['status'] === 200 && stripos($r['body'], $needle) !== false;
    tcase('RBA-02g', "a Cashier cannot open {$page} (no financials.view)", !$shown, 'status ' . $r['status'] . ($shown ? ', financial content shown' : ''), 'RV-01');
}
$dash = http($port, 'GET', '/index.php', $jc);
tcase('RBA-03', 'a Cashier dashboard shows no profit figures', !(stripos($dash['body'], 'Gross profit') !== false || stripos($dash['body'], 'Net profit') !== false), 'status ' . $dash['status'], 'RV-01');

$sc = fn() => (int)Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$T]);
$s0 = $sc();
http($port, 'POST', '/sales.php', $jo, ['csrf_token' => $to, 'action' => 'create_sale', 'sale_date' => date('Y-m-d'), 'items' => [['product_id' => $pOwn, 'quantity' => 1, 'unit_price' => '100']]]);
$ctrl = $sc() === $s0 + 1; $s0 = $sc();
if (!$ctrl) tcase('RBA-01a', 'an Accountant cannot record a sale (no sales.record)', null, 'owner control failed', 'RV-01');
else http($port, 'POST', '/sales.php', $ja, ['csrf_token' => $ta, 'action' => 'create_sale', 'sale_date' => date('Y-m-d'), 'items' => [['product_id' => $pCas, 'quantity' => 1, 'unit_price' => '100']]]);
if ($ctrl) tcase('RBA-01a', 'an Accountant cannot record a sale (no sales.record)', $sc() === $s0, 'sales now ' . $sc(), 'RV-01');

$denials = (int)Database::fetchValue("SELECT COUNT(*) FROM tenant_audit_log WHERE tenant_id = ? AND action = 'permission.denied'", [$T]);
tcase('RBA-02h', 'refused attempts appear in the audit log', $denials > 0, $denials . ' denial(s) logged');

echo "\n=== TEN: another business cannot read or change this one ===\n";
$T2 = planTenant('ten-other', 'enterprise');
$o2 = planUser($T2, 'pl_other');
$roles2 = RoleModel::ensureSystemRoles($T2); Database::query('UPDATE users SET role_id=? WHERE id=?', [$roles2['Owner'], $o2]);
$jx = newJar(); loginAs($port, 'pl_other', $jx);
$leak = [];
foreach (['/sales.php?action=view&id=' . $saleCas => 'Cashier Probe', '/sales.php?action=receipt&id=' . $saleCas => 'Cashier Probe', '/products.php?action=edit&id=' . $pCas => 'Cashier Probe',
          '/movements.php?product_id=' . $pCas . '&from=2000-01-01&to=2100-01-01' => 'Cashier Probe', '/inventory.php' => 'Cashier Probe'] as $path => $needle) {
    $r = http($port, 'GET', $path, $jx);
    if (stripos($r['body'], $needle) !== false) $leak[] = $path;
}
tcase('TEN-01', 'pages with another business id show nothing of it', !$leak, $leak ? 'leaked on: ' . implode(', ', $leak) : '');
$tx = csrfFrom($port, '/security.php', $jx);
asTenant($T, $ownerId);
$pTen = planProduct($T, 'Isolation Probe', 10000, 5000, 10);
$saleTen = SaleModel::create(date('Y-m-d'), [['product_id' => $pTen, 'quantity' => 1, 'unit_price' => 10000]])['sale_id'];
http($port, 'POST', '/products.php', $jx, ['csrf_token' => $tx, 'action' => 'update', 'id' => $pTen, 'category_id' => $cat, 'name' => 'Hijack', 'cost_price' => '1', 'selling_price' => '1', 'unit' => 'pieces', 'reorder_level' => 0]);
http($port, 'POST', '/sales.php', $jx, ['csrf_token' => $tx, 'action' => 'void', 'sale_id' => $saleTen]);
http($port, 'POST', '/products.php', $jx, ['csrf_token' => $tx, 'action' => 'delete', 'id' => $pTen]);
tcase('TEN-02', 'posting another business ids changes nothing', $price($pTen) === 10000 && Database::fetchValue('SELECT name FROM products WHERE id=?', [$pTen]) === 'Isolation Probe' && $status($saleTen) === 'completed' && !$deleted($pTen), 'price ' . $price($pTen) . ', status ' . $status($saleTen));

echo "\n=== ACC: forms without a token ===\n";
foreach (['/login.php', '/forgot_password.php'] as $path) {
    $r = http($port, 'GET', $path, newJar());
    tcase('ACC-07', "{$path} form carries a CSRF token", str_contains($r['body'], 'csrf_token'), '', 'RV-20');
}
stopTestServer($proc);
