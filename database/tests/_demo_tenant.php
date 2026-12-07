<?php
/**
 * Demo tenant seeder - a disposable, ready-to-click account for front-end testing.
 *
 *   php database/tests/_demo_tenant.php create    # (re)create, prints login + tenant id
 *   php database/tests/_demo_tenant.php destroy   # remove it and all its data
 *
 * Business name is '__DEMO__ BIZLQ'; login is demo / demopass123. Pro plan + Enterprise
 * eligibility are pre-set so you can walk the upgrade wizard. NEVER touches tenant #1.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

const DEMO_NAME = '__DEMO__ BIZLQ';
$mode = $argv[1] ?? '';

/** Wipe the demo tenant (all tables, FK-safe order). */
function destroyDemo(): void
{
    $t = Database::fetchOne('SELECT id FROM tenants WHERE business_name = ?', [DEMO_NAME]);
    if (!$t) { fwrite(STDOUT, "No demo tenant to remove.\n"); return; }
    $id = (int)$t['id'];
    foreach ([
        'role_permissions','roles','password_resets','tier_snapshots','upgrade_sessions',
        'stock_by_location','locations','financial_ledger','sale_items','sales','stock_movements',
        'closing_stock_records','opening_stock_records','business_days','expenses','inventory',
        'products','categories','email_verifications','users','tenants',
    ] as $tbl) {
        $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
        try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}` = ?", [$id]); } catch (Throwable $e) {}
    }
    fwrite(STDOUT, "Removed demo tenant #{$id}.\n");
}

if ($mode === 'destroy') { destroyDemo(); exit; }

if ($mode === 'create') {
    destroyDemo(); // idempotent

    Database::query(
        "INSERT INTO tenants (business_name, email, plan, plan_source, tier, enterprise_eligible)
         VALUES (?, 'demo@bizlq.local', 'pro', 'override', 'smb', 1)",
        [DEMO_NAME]
    );
    $tid = (int)Database::lastInsertId();

    Database::query(
        "INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash)
         VALUES (?, ?, 1, 'demo', 'demo@bizlq.local', 1, ?)",
        [$tid, RoleModel::ensureSystemRoles($tid)['Owner'], password_hash('demopass123', PASSWORD_BCRYPT)]
    );

    // Two categories + products (some low / out of stock so notifications show).
    $catalog = [
        'Beverages' => [['Coca-Cola 50cl', 40, 10], ['Bottled Water', 3, 10], ['Orange Juice', 0, 5]],
        'Snacks'    => [['Potato Chips', 25, 5], ['Digestive Biscuits', 8, 10]],
    ];
    foreach ($catalog as $cat => $products) {
        Database::query('INSERT INTO categories (tenant_id, name) VALUES (?, ?)', [$tid, $cat]);
        $cid = (int)Database::lastInsertId();
        foreach ($products as [$name, $qty, $reorder]) {
            Database::query(
                "INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level)
                 VALUES (?, ?, ?, ?, ?, 'pieces', ?)",
                [$tid, $cid, $name, 10000, 15000, $reorder]   // kobo: cost 100.00, price 150.00
            );
            $pid = (int)Database::lastInsertId();
            // Opening stock through the ledger, as the app does.
            Database::query('INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?, ?, 0)', [$tid, $pid]);
            if ($qty > 0) { Database::beginTransaction(); InventoryModel::postMovement($pid, $qty, 'adjustment', null, 'Initial stock on product creation', $tid); Database::commit(); }
        }
    }

    $uid = (int)Database::fetchValue("SELECT id FROM users WHERE tenant_id = ? AND username = 'demo'", [$tid]);
    $_SESSION['tenant_id'] = $tid; $_SESSION['user_id'] = $uid;
    $enterprise = ($argv[2] ?? '') === 'enterprise';
    if ($enterprise) {
        // Enterprise surfaces for csp_check.js: tier, roles, Main location.
        Database::query("UPDATE tenants SET tier = 'enterprise', tier_activated_at = NOW() WHERE id = ?", [$tid]);
        setting($tid, 'day.mode', 'daily');
        $roles = RoleModel::ensureSystemRoles($tid);
        Database::query('UPDATE users SET role_id = ? WHERE id = ?', [$roles['Owner'], $uid]);
        if (method_exists('LocationModel', 'ensureMain')) LocationModel::ensureMain($tid);
    }

    fwrite(STDOUT, "\n✅ Demo tenant #{$tid} ready.\n");
    fwrite(STDOUT, "   URL:      http://127.0.0.1:8090/login.php (run php database/tests/serve.php first)\n");
    fwrite(STDOUT, "   Username: demo\n");
    fwrite(STDOUT, "   Password: demopass123\n");
    fwrite(STDOUT, '   Plan: Pro · Tier: ' . ($enterprise ? 'Enterprise' : 'SMB (add "enterprise" for the Enterprise tier)') . "\n");
    exit;
}

fwrite(STDERR, "Usage: php database/tests/_demo_tenant.php create [enterprise] | destroy\n");
exit(1);
