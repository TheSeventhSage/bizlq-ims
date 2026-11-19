<?php
/** HTTP e2e fixture: create/tear-down a logged-in-capable trialing tenant. */
if (PHP_SAPI !== 'cli') { exit; }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$mode = $argv[1] ?? '';

if ($mode === 'setup') {
    $trial = date('Y-m-d H:i:s', strtotime('+14 days'));
    Database::query(
        "INSERT INTO tenants (business_name, email, plan, plan_source, trial_ends_at)
         VALUES ('__E2E_TEST__','e2e@bizlq.local','free','none',?)", [$trial]
    );
    $t = (int)Database::lastInsertId();
    Database::query(
        "INSERT INTO users (tenant_id, username, email, email_verified, password_hash, role_id)
         VALUES (?, 'e2e_admin', 'e2e@bizlq.local', 1, ?, ?)",
        [$t, password_hash('e2e_pass123', PASSWORD_BCRYPT), RoleModel::ensureSystemRoles($t)['Owner']]
    );
    Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, ?)", [$t, 'E2ECat_' . $t]);
    $c = (int)Database::lastInsertId();
    foreach (['E2E-Alpha' => 40, 'E2E-Beta' => 25] as $name => $qty) {
        Database::query(
            "INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level)
             VALUES (?,?,?,?,?,'pieces',5)", [$t, $c, $name, 1000, 2000]   // kobo: cost 10.00, price 20.00
        );
        $p = (int)Database::lastInsertId();
        Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,?)", [$t, $p, $qty]);
    }
    echo "{$t}\n";
    exit;
}

if ($mode === 'cleanup') {
    $t = (int)$argv[2];
    foreach (['financial_ledger','sale_items','sales','stock_movements','closing_stock_records',
              'opening_stock_records','business_days','inventory','products','categories','users','tenants'] as $tbl) {
        $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
        Database::query("DELETE FROM `{$tbl}` WHERE `{$col}`=?", [$t]);
    }
    echo "cleaned {$t}\n";
    exit;
}

if ($mode === 'onhand') { // print on-hand for the tenant's products
    $t = (int)$argv[2];
    foreach (Database::fetchAll("SELECT p.name, i.quantity FROM products p JOIN inventory i ON i.product_id=p.id WHERE p.tenant_id=? ORDER BY p.name", [$t]) as $r) {
        echo $r['name'] . '=' . $r['quantity'] . ' ';
    }
    echo "\n";
    exit;
}
