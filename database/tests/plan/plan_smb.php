<?php
// Plan CAT, RET, DAY, OPS, STK, INT for a small shop and the Customer sync link.
require __DIR__ . '/_plan.php';
$today = date('Y-m-d');

echo "\n=== P1 kiosk: day, sales, cost, refunds ===\n";
$T = planTenant('kiosk', 'smb'); $u = planUser($T, 'ps_owner'); asTenant($T, $u);
// The owner chose weighted average, so stock keeps the cost it was bought at (RV-17).
Database::query("INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_at) VALUES (?, 'stock.costing', '\"average\"', NOW())", [$T]);
$p = planProduct($T, 'Peak Milk', 50000, 30000, 20);
Database::query('UPDATE stock_movements SET created_at = NOW() - INTERVAL 5 MINUTE WHERE product_id = ?', [$p]);
OpeningStockModel::saveBulk($today, [['product_id' => $p, 'quantity' => 20, 'suggested_qty' => 20, 'reason' => '', 'custom_note' => '', 'notes' => '']]);
BusinessDayModel::openDay();
SaleModel::create($today, [['product_id' => $p, 'quantity' => 13, 'unit_price' => 50000]]);
$exp = null; foreach (ClosingStockModel::getForDate($today, $T) as $r) if ((int)$r['product_id'] === $p) $exp = (float)$r['expected_qty'];
tcase('DAY-02', 'stock added before opening is not counted twice: expected 7 equals on hand', abs($exp - 7) < 0.001 && abs(onHand($p) - 7) < 0.001, 'expected ' . $exp . ', on hand ' . onHand($p), 'RV-02');

Database::query('UPDATE products SET cost_price = 80000 WHERE id = ?', [$p]);
$s = SaleModel::create($today, [['product_id' => $p, 'quantity' => 1, 'unit_price' => 50000]]);
$cogs = (int)Database::fetchValue('SELECT cogs FROM sales WHERE id = ?', [$s['sale_id']]);
tcase('CAT-03', 'stock bought at N300 keeps its cost after the cost price is raised to N800', $cogs === 30000, 'COGS of the next sale is N' . number_format($cogs / 100, 2), 'RV-17');

[$proc, $port] = startTestServer(['IMS_TEST_INTEGRATION' => '0']);
$j = newJar(); loginAs($port, 'ps_owner', $j);
$r = http($port, 'GET', '/returns.php', $j);
tcase('RET-03', 'a small shop can record a refund on a later day', $r['status'] === 200 && stripos($r['body'], 'return') !== false, 'returns page: status ' . $r['status'] . ($r['location'] ? ' to ' . $r['location'] : ''), 'RV-15');
$cl = http($port, 'GET', '/closing_stock.php?gate=1&date=' . $today, $j);
$prefilled = preg_match('/name="physical_qty\[' . $p . '\]"[^>]*value="7(\.00)?"/', $cl['body']) || preg_match('/value="7(\.00)?"[^>]*name="physical_qty\[' . $p . '\]"/', $cl['body']);
$hasForm = str_contains($cl['body'], 'physical_qty[' . $p . ']');
if ($hasForm && !$prefilled && preg_match('/name="physical_qty\[' . $p . '\]"[^>]*>/s', $cl['body'], $mm)) $prefilled = (bool)preg_match('/value="[0-9.]+"/', $mm[0]);
tcase('DAY-04', 'the day-close count is typed by the person counting, not pre-filled', $hasForm ? !$prefilled : null, $hasForm ? ($prefilled ? 'physical count arrives pre-filled: ' . ($mm[0] ?? '') : 'not pre-filled') : 'closing form not shown (status ' . $cl['status'] . ')', 'RV-23');
stopTestServer($proc);

echo "\n=== OPS-04: database clock ===\n";
// The connection itself must say +01:00, whatever the server's own zone is.
$sessionTz = (string)Database::fetchValue('SELECT @@session.time_zone');
$appMatchesDb = Database::fetchValue('SELECT CURDATE()') === $today;
tcase('OPS-04', 'the app pins the database to Lagos time, so dates agree on a UTC server', $sessionTz === '+01:00' && $appMatchesDb,
      "session time_zone {$sessionTz}; database date " . Database::fetchValue('SELECT CURDATE()') . ", app date {$today}", 'RV-18');

echo "\n=== STK-05: drift on businesses that are not test businesses ===\n";
$rows = Database::fetchAll("SELECT i.tenant_id, t.business_name, COUNT(*) n FROM inventory i JOIN tenants t ON t.id = i.tenant_id
                            WHERE t.business_name NOT LIKE '\\_\\_%' AND ABS(i.quantity - (SELECT COALESCE(SUM(m.quantity),0) FROM stock_movements m WHERE m.product_id = i.product_id)) > 0.001
                            GROUP BY i.tenant_id, t.business_name");
tcase('STK-05', 'no business has stock that differs from its ledger', !$rows, implode('; ', array_map(fn($r) => '#' . $r['tenant_id'] . ' ' . $r['business_name'] . ': ' . $r['n'] . ' product(s)', $rows)), 'RV-22');
$neg = (int)Database::fetchValue('SELECT COUNT(*) FROM stock_movements WHERE balance_after < 0');
tcase('STK-05b', 'no ledger row shows a negative balance', $neg === 0, $neg . ' row(s)', 'RV-22');

echo "\n=== INT: Customer sync ===\n";
if (!Crm::enabled()) {
    tcase('INT-06', 'a sale made right after a business is switched on is in the feed', null, 'integration is off in this environment');
} else {
    $Ti = planTenant('int', 'smb'); $ui = planUser($Ti, 'ps_int'); asTenant($Ti, $ui);
    BusinessDayModel::openDay();
    $pi = planProduct($Ti, 'Sync item', 10000, 5000, 10);
    FeedModel::enableTenant($Ti); Crm::flush();
    $s = SaleModel::create($today, [['product_id' => $pi, 'quantity' => 1, 'unit_price' => 10000]], '', ['customer_phone' => '08035550111', 'customer_name' => 'Sync Test']);
    $ptr = (int)Database::fetchValue("SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ? AND entity = 'sale' AND entity_id = ?", [$Ti, (int)$s['sale_id']]);
    tcase('INT-06', 'a sale made right after a business is switched on is in the feed', $ptr === 1, $ptr . ' pointer(s)');

    $Tb = planTenant('int-b', 'smb'); $ub = planUser($Tb, 'ps_intb'); asTenant($Tb, $ub);
    BusinessDayModel::openDay();
    $pb = planProduct($Tb, 'Other shop item', 10000, 5000, 10);
    $sb = SaleModel::create($today, [['product_id' => $pb, 'quantity' => 1, 'unit_price' => 10000]]);
    FeedModel::acknowledge(['through_id' => 0, 'links' => [['entity' => 'sale', 'entity_id' => (int)$sb['sale_id'], 'crm_customer_id' => 999999]]]);
    $linked = Database::fetchValue('SELECT crm_customer_id FROM sales WHERE id = ?', [(int)$sb['sale_id']]);
    tcase('INT-05', 'an acknowledgement cannot link a sale of a business that has Customer sync off', $linked === null, 'crm_customer_id is now ' . var_export($linked, true), 'RV-21');
}
