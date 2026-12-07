<?php
// Gate: the pricing calculator, by examples, properties and the legacy figures.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

use Ims\Modules\Tax\Pricing;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

echo "\n=== P1: worked examples ===\n";
$p = Pricing::price([['unit_price' => 100000, 'qty' => 1, 'rate' => 7.5]]);
check('VAT 7.5% added on N1,000.00 is N75.00, gross N1,075.00 (SAL-03)', $p['tax'] === 7500 && $p['gross'] === 107500 && $p['net'] === 100000);
$p = Pricing::price([['unit_price' => 107500, 'qty' => 1, 'rate' => 7.5]], 0, true);
check('VAT included: shelf N1,075.00 is what the customer pays; N75.00 of it is VAT (SAL-05, RV-07)', $p['gross'] === 107500 && $p['tax'] === 7500 && $p['net'] === 100000);
$p = Pricing::price([['unit_price' => 13, 'qty' => 1, 'rate' => 7.5]]);
check('VAT on 13 kobo rounds half-up to 1 kobo (SAL-04)', $p['tax'] === 1);
$p = Pricing::price(array_map(fn($k) => ['unit_price' => $k, 'qty' => 1], [100, 100, 100, 100, 1]), 3);
$shares = array_column($p['lines'], 'discount');
check('the F-049 basket: no share is negative and the shares add up to the discount', min($shares) >= 0 && array_sum($shares) === 3 && $p['net'] === 398, json_encode($shares));
$p = Pricing::price([['unit_price' => 4500000, 'qty' => 2, 'discount' => 50000, 'rate' => 7.5], ['unit_price' => 30000, 'qty' => 10]], 100000);
check('the golden sale: discounts 146757 and 3243, tax 663993', array_column($p['lines'], 'discount') === [146757, 3243] && $p['tax'] === 663993 && $p['net'] === 9150000);
$p = Pricing::price([['unit_price' => 1000, 'qty' => 1, 'discount' => 5000]], 0);
check('a line discount larger than the line is capped at the line', $p['lines'][0]['discount'] === 1000 && $p['net'] === 0);
$p = Pricing::price([['unit_price' => 1000, 'qty' => 1]], 99999);
check('an order discount larger than the basket is capped at the basket', $p['discount'] === 1000 && $p['gross'] === 0);
$p = Pricing::price([['unit_price' => 33333, 'qty' => '0.3333']]);
check('fractional quantities price to the kobo (0.3333 x N333.33 = N111.10)', $p['net'] === 11110, (string)$p['net']);

echo "\n=== P2: properties on 3,000 random baskets ===\n";
mt_srand(7);
$bad = [];
for ($t = 0; $t < 3000; $t++) {
    $lines = [];
    for ($n = mt_rand(1, 6); $n > 0; $n--) {
        $lines[] = ['unit_price' => mt_rand(0, 5) === 0 ? mt_rand(1, 99) : mt_rand(100, 5000000), 'qty' => mt_rand(0, 3) === 0 ? mt_rand(1, 99999) / 10000 : mt_rand(1, 20),
                    'discount' => mt_rand(0, 3) === 0 ? mt_rand(0, 200000) : 0, 'rate' => [0, 7.5, 7.5, 5, 12.5][mt_rand(0, 4)]];
    }
    $od = mt_rand(0, 2) === 0 ? mt_rand(0, 500000) : 0;
    foreach ([false, true] as $incl) {
        $p = Pricing::price($lines, $od, $incl);
        $sumAfter = 0; $sumShares = 0; $net = 0; $tax = 0; $gross = 0;
        foreach ($p['lines'] as $i => $l) {
            $lineDisc = min(max($lines[$i]['discount'], 0), $l['list_total']);
            $share = $l['discount'] - $lineDisc;
            $sumAfter += $l['list_total'] - $lineDisc; $sumShares += $share;
            if ($share < 0 || $share > $l['list_total'] - $lineDisc) $bad[] = "share {$share}";
            if ($l['net'] + $l['tax'] !== $l['gross'] || $l['tax'] < 0 || $l['net'] < 0) $bad[] = 'line sum';
            $net += $l['net']; $tax += $l['tax']; $gross += $l['gross'];
        }
        if ($sumShares !== min($od, $sumAfter)) $bad[] = "shares {$sumShares} vs " . min($od, $sumAfter);
        if ($net !== $p['net'] || $tax !== $p['tax'] || $gross !== $p['gross']) $bad[] = 'totals';
        if ($incl && $gross !== $sumAfter - $sumShares) $bad[] = 'inclusive gross is not the shelf amount';
        if (count($bad) > 5) break 2;
    }
}
check('no share negative or over its line; shares sum to the discount; net + tax = gross; totals = sum of lines; included VAT keeps the shelf amount', !$bad, implode('; ', array_slice($bad, 0, 5)));

echo "\n=== P3: same figures as today's sales (no order discount) ===\n";
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, enterprise_eligible, tier_activated_at) VALUES ('__PRICING__', ?, 'enterprise', 'override', 'enterprise', 1, NOW())", ['pr' . uniqid() . '@bizlq.local']);
$T = (int)Database::lastInsertId();
setting($T, 'day.mode', 'daily');
register_shutdown_function(function () use ($T) {
    foreach (['financial_ledger', 'sale_cost_lots', 'sale_batches', 'sale_items', 'sales', 'stock_movements', 'cost_lots', 'stock_by_location', 'inventory', 'products', 'categories', 'tax_classes', 'locations', 'business_days', 'tenant_audit_log', 'users', 'tenants'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE " . ($tbl === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$T]); } catch (Throwable) {}
    }
});
Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, ?, ?, 1, 'x')", [$T, ownerRole($T), 'pr_' . uniqid(), uniqid() . '@pr.test']);
$_SESSION['tenant_id'] = $T; $_SESSION['user_id'] = (int)Database::lastInsertId();
if (method_exists('LocationModel', 'ensureMain')) LocationModel::ensureMain($T);
BusinessDayModel::openDay();
$classes = [];
foreach ([7.5, 5.0, 12.5] as $r) { TaxModel::create(['name' => "R{$r}", 'rate' => $r], $T); $classes[(string)$r] = (int)Database::fetchValue('SELECT id FROM tax_classes WHERE tenant_id = ? AND name = ?', [$T, "R{$r}"]); }
$products = [];
foreach ([0, 7.5, 5.0, 12.5] as $r) {
    Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$T, "C{$r}"]);
    $c = (int)Database::lastInsertId();
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',0)", [$T, $c, "P{$r}", 1000, 2000]);
    $pid = (int)Database::lastInsertId();
    Database::query('INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,0)', [$T, $pid]);
    Database::beginTransaction(); InventoryModel::postMovement($pid, 1000000, 'adjustment', null, 'stock', $T); Database::commit();
    if ($r > 0) TaxModel::setProductClass($pid, $classes[(string)$r], $T);
    $products[] = [$pid, $r];
}
$diff = []; $compared = 0;
for ($t = 0; $t < 150; $t++) {
    $items = []; $lines = [];
    for ($n = mt_rand(1, 4); $n > 0; $n--) {
        [$pid, $r] = $products[mt_rand(0, 3)];
        $price = mt_rand(100, 900000); $qty = mt_rand(0, 2) === 0 ? mt_rand(1, 199) / 100 : mt_rand(1, 9); $disc = mt_rand(0, 2) === 0 ? mt_rand(0, 50000) : 0;
        $items[] = ['product_id' => $pid, 'quantity' => $qty, 'unit_price' => $price, 'discount' => $disc, 'free' => true];
        $lines[] = ['unit_price' => $price, 'qty' => $qty, 'discount' => $disc, 'rate' => $r];
    }
    $s = SaleModel::create(date('Y-m-d'), $items);
    if (!$s['success']) { $diff[] = 'sale refused: ' . $s['error']; continue; }
    $legacy = Database::fetchAll('SELECT line_revenue, discount_amount, tax_amount FROM sale_items WHERE sale_id = ? ORDER BY id', [$s['sale_id']]);
    $p = Pricing::price($lines);
    foreach ($p['lines'] as $i => $l) {
        if ((int)$legacy[$i]['line_revenue'] !== $l['net'] || (int)$legacy[$i]['discount_amount'] !== $l['discount'] || (int)$legacy[$i]['tax_amount'] !== $l['tax']) {
            $diff[] = "sale {$s['sale_id']} line {$i}: legacy " . json_encode($legacy[$i]) . ' new ' . json_encode($l);
        }
    }
    $compared++;
}
check("{$compared} real sales: every line's net, discount and VAT equal the new calculator to the kobo", !$diff && $compared === 150, implode(' | ', array_slice($diff, 0, 3)));

$gap = Pricing::price([1 => ['unit_price' => 10000, 'qty' => 1, 'rate' => 7.5], 2 => ['unit_price' => 10000, 'qty' => 1, 'rate' => 7.5]]);
check('lines keyed from 1 still get their VAT', $gap['tax'] === 1500, 'tax=' . $gap['tax']);
try { Pricing::price([['unit_price' => -500, 'qty' => 1]]); $neg = false; } catch (InvalidArgumentException) { $neg = true; }
check('a negative price is refused', $neg);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
