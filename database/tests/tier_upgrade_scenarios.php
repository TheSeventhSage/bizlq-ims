<?php
/**
 * Phase 1 tier / upgrade-wizard scenario tests (FR-TIER, FR-UPG, INV-1/2/3).
 *
 * Drives the REAL Tier/UpgradeModel against an isolated, disposable test tenant and
 * asserts: SMB stays unaffected while a wizard is in progress (INV-1), the commit is
 * the only path that flips tier and backfills inventory→Main Location exactly
 * (FR-UPG-08/09), and upgrade→downgrade→re-upgrade is lossless & reversible-by-hiding
 * (NFR-COMPAT-02 / FR-TIER-07).
 *
 *   php database/tests/tier_upgrade_scenarios.php
 *
 * The test tenant and all its rows are hard-deleted on exit (even on fatal error).
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results;
    $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}

// ── Isolated test tenant ────────────────────────────────────────────────────────
Database::query(
    "INSERT INTO tenants (business_name, email, plan, plan_source) VALUES ('__TIER_TEST__','tier@bizlq.local','pro','override')"
);
$TENANT = (int)Database::lastInsertId();
$_SESSION['tenant_id'] = $TENANT;

register_shutdown_function(function () use ($TENANT) {
    foreach ([
        'tier_snapshots','upgrade_sessions','stock_by_location','locations',
        'role_permissions','roles','inventory','products','categories','tenants'
    ] as $t) {
        $col = $t === 'tenants' ? 'id' : 'tenant_id';
        try { Database::query("DELETE FROM `{$t}` WHERE `{$col}` = ?", [$TENANT]); } catch (Throwable $e) {}
    }
    fwrite(STDOUT, "\nCleaned up test tenant #{$TENANT}.\n");
});

// ── Catalog: 2 categories, 3 products with on-hand ────────────────────────────────
function makeCat(int $tenant, string $name): int {
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$tenant, $name . '_' . uniqid()]);
    return (int)Database::lastInsertId();
}
function makeProduct(int $tenant, int $cat, string $name, float $qty): int {
    Database::query(
        "INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level)
         VALUES (?,?,?,10,20,'pieces',0)", [$tenant, $cat, $name]
    );
    $pid = (int)Database::lastInsertId();
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$tenant, $pid, $qty]);
    return $pid;
}
$catA = makeCat($TENANT, 'Drinks');
$catB = makeCat($TENANT, 'Snacks');
$p1 = makeProduct($TENANT, $catA, 'Cola',  40);
$p2 = makeProduct($TENANT, $catA, 'Water', 25);
$p3 = makeProduct($TENANT, $catB, 'Chips', 12);

$smbInventory = Database::fetchAll('SELECT product_id, quantity FROM inventory WHERE tenant_id=? ORDER BY product_id', [$TENANT]);
$invMap = fn() => array_column(
    Database::fetchAll('SELECT product_id, quantity FROM inventory WHERE tenant_id=? ORDER BY product_id', [$TENANT]),
    'quantity', 'product_id'
);
$mainAt = fn() => array_map(fn($pid) => LocationModel::productQtyAt((int)$pid, (int)LocationModel::mainId($GLOBALS['TENANT']), $GLOBALS['TENANT']), array_combine(array_keys($invMap()), array_keys($invMap())));
$sblMap = fn() => array_column(
    Database::fetchAll('SELECT product_id, quantity FROM stock_by_location WHERE tenant_id=? ORDER BY product_id', [$TENANT]),
    'quantity', 'product_id'
);

echo "\n=== Scenario A: default tier is SMB; enterprise features inert (INV-1) ===\n";
check('tenant starts on SMB tier', Tier::current() === 'smb', 'tier=' . Tier::current());
check('not enterprise, features off', !Tier::isEnterprise() && !Tier::feature('locations'), '');
check('not eligible until granted', !Tier::isEligible(), '');

echo "\n=== Scenario B: commit refused before eligibility (FR-UPG-01 / INV-3) ===\n";
$r = UpgradeModel::commit();
check('commit blocked when ineligible', $r['success'] === false, $r['error'] ?? '');
check('tier still SMB after refused commit', Tier::current() === 'smb', '');

// Grant eligibility (simulates the super-admin grant / self-serve qualification).
Database::query('UPDATE tenants SET enterprise_eligible=1 WHERE id=?', [$TENANT]);
check('eligible unlocks wizard, tier unchanged', Tier::isEligible() && Tier::current() === 'smb', '');

echo "\n=== Scenario C: wizard is non-blocking; SMB untouched mid-flow (FR-UPG-02) ===\n";
UpgradeModel::saveStage('scaffold', ['scaffold' => [
    'company_legal_name' => 'Tier Test Ltd', 'main_location_name' => 'HQ Warehouse',
]]);
UpgradeModel::saveStage('enrich', ['enrichment' => [
    'categories' => [ (string)$catA => ['tax_class' => 'Standard VAT', 'batch_tracked' => true, 'default_supplier' => 'Acme'] ],
    'overrides'  => [ (string)$p2 => ['batch_tracked' => false] ], // Water overrides its category
]]);
check('tier still SMB while session in_progress', Tier::current() === 'smb', '');
check('inventory unchanged mid-wizard', $invMap() == array_column($smbInventory, 'quantity', 'product_id'), '');

echo "\n=== Scenario D: enrichment inheritance + per-product override (FR-UPG-04/05) ===\n";
$data = UpgradeModel::data();
$effCola  = UpgradeModel::effectiveEnrichment($catA, $p1, $data); // inherits category
$effWater = UpgradeModel::effectiveEnrichment($catA, $p2, $data); // overrides batch_tracked
check('Cola inherits category batch_tracked=true', !empty($effCola['batch_tracked']), '');
check('Water override wins (batch_tracked=false)', array_key_exists('batch_tracked',$effWater) && $effWater['batch_tracked'] === false, '');
$prev = UpgradeModel::preview();
check('preview counts all 3 products for Main Location', $prev['product_count'] === 3, 'n=' . $prev['product_count']);
check('preview names Main Location from scaffold', $prev['main_location'] === 'HQ Warehouse', $prev['main_location']);

echo "\n=== Scenario E: commit flips tier + backfills inventory→Main Location (FR-UPG-08/09) ===\n";
$r = UpgradeModel::commit();
check('commit succeeds', $r['success'] === true, $r['error'] ?? '');
check('tier is now enterprise', Tier::current() === 'enterprise', 'tier=' . Tier::current());
check('enterprise features now on', Tier::feature('locations') && Tier::feature('rbac'), '');
$mainLoc = Database::fetchOne('SELECT id,name,is_main FROM locations WHERE tenant_id=? AND is_main=1', [$TENANT]);
check('single Main Location created, named from scaffold', $mainLoc && $mainLoc['name'] === 'HQ Warehouse', $mainLoc['name'] ?? 'none');
check('Main stores no row and its derived stock equals inventory (F-054)', $sblMap() === [] && array_map('floatval', $mainAt()) == array_map('floatval', $invMap()), json_encode($sblMap()));
$upgUpgrade = (int)Database::fetchValue("SELECT COUNT(*) FROM tier_snapshots WHERE tenant_id=? AND kind='upgrade'", [$TENANT]);
check('upgrade snapshot recorded', $upgUpgrade === 1, 'n=' . $upgUpgrade);

echo "\n=== Scenario F: re-commit refused when already Enterprise (FR-TIER-04 guard) ===\n";
$r = UpgradeModel::commit();
check('second commit refused', $r['success'] === false, $r['error'] ?? '');

echo "\n=== Scenario G: downgrade hides, never deletes (FR-TIER-07/08) ===\n";
$locBefore = (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE tenant_id=?', [$TENANT]);
$sblBefore = $sblMap();
$r = UpgradeModel::downgrade('test downgrade');
check('downgrade succeeds', $r['success'] === true, $r['error'] ?? '');
check('presents as SMB again', Tier::current() === 'smb', 'tier=' . Tier::current());
check('enterprise data retained (locations kept)', (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE tenant_id=?', [$TENANT]) === $locBefore, '');
check('stock_by_location retained (hidden, not deleted)', $sblMap() == $sblBefore, '');

echo "\n=== Scenario H: re-upgrade restores without re-entry / no duplication (NFR-COMPAT-02) ===\n";
// A fresh wizard session is needed after the previous one committed.
UpgradeModel::saveStage('scaffold', ['scaffold' => ['main_location_name' => 'HQ Warehouse']]);
$r = UpgradeModel::commit();
check('re-upgrade succeeds', $r['success'] === true, $r['error'] ?? '');
check('tier enterprise again', Tier::current() === 'enterprise', '');
check('still exactly one Main Location (reused, not duplicated)',
    (int)Database::fetchValue('SELECT COUNT(*) FROM locations WHERE tenant_id=? AND is_main=1', [$TENANT]) === 1, '');
check('after re-upgrade Main still stores no row and equals inventory', $sblMap() === [] && array_map('floatval', $mainAt()) == array_map('floatval', $invMap()), json_encode($sblMap()));

// ── Summary ───────────────────────────────────────────────────────────────────────
$passed = count(array_filter($results, fn($r) => $r['ok']));
$total  = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
