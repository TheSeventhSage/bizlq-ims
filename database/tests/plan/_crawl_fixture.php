<?php
// Builds (or removes) the Enterprise business the browser sweep signs in to.
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../_test_bootstrap.php';
if (($argv[1] ?? '') === 'remove') {
    foreach (Database::fetchAll("SELECT id FROM tenants WHERE business_name = '__PLAN__ crawl'") as $t) {
        foreach (['return_lines', 'returns', 'customer_payments', 'invoices', 'customers', 'financial_ledger', 'sale_items', 'sales', 'stock_movements', 'opening_stock_records',
                  'closing_stock_records', 'business_days', 'expenses', 'inventory', 'products', 'categories', 'locations', 'suppliers', 'tenant_audit_log', 'role_permissions', 'roles', 'users', 'tenants'] as $tbl) {
            $col = $tbl === 'tenants' ? 'id' : 'tenant_id';
            try { Database::query("DELETE FROM `{$tbl}` WHERE `{$col}` = ?", [$t['id']]); } catch (Throwable $e) {}
        }
    }
    exit("removed\n");
}
Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier) VALUES ('__PLAN__ crawl', ?, 'enterprise', 'override', 'enterprise')", ['crawl' . uniqid() . '@bizlq.local']);
$t = (int)Database::lastInsertId();
setting($t, 'day.mode', 'daily');
Database::query("INSERT INTO users (tenant_id, role_id, is_active, username, email, email_verified, password_hash) VALUES (?, ?, 1, 'plan_crawl', 'plan_crawl@plan.test', 1, ?)", [$t, ownerRole($t), password_hash('pw-123456', PASSWORD_BCRYPT)]);
$u = (int)Database::lastInsertId();
$_SESSION['tenant_id'] = $t; $_SESSION['user_id'] = $u;
$roles = RoleModel::ensureSystemRoles($t);
Database::query('UPDATE users SET role_id = ? WHERE id = ?', [$roles['Owner'], $u]);
if (method_exists('LocationModel', 'ensureMain')) LocationModel::ensureMain($t);
BusinessDayModel::openDay();
Database::query("INSERT INTO categories (tenant_id, name) VALUES (?, 'Provisions')", [$t]); $c = (int)Database::lastInsertId();
$ids = [];
foreach ([['Peak Milk 400g', 450000, 300000], ['Indomie Carton', 650000, 500000], ['Golden Penny Semovita 1kg', 290000, 200000]] as [$n, $sp, $cp]) {
    Database::query("INSERT INTO products (tenant_id, category_id, name, cost_price, selling_price, unit, reorder_level) VALUES (?,?,?,?,?,'pieces',5)", [$t, $c, $n, $cp, $sp]);
    $p = (int)Database::lastInsertId(); $ids[] = $p;
    Database::query("INSERT INTO inventory (tenant_id, product_id, quantity) VALUES (?,?,0)", [$t, $p]);
    Database::beginTransaction(); InventoryModel::postMovement($p, 40, 'adjustment', null, 'Initial stock on product creation', $t); Database::commit();
}
[$ok, $cust] = CustomerModel::create(['name' => 'Mama Chidi', 'phone' => '0803 555 0100', 'credit_limit' => 10000000]);
SaleModel::create(date('Y-m-d'), [['product_id' => $ids[0], 'quantity' => 2, 'unit_price' => 450000]]);
SaleModel::create(date('Y-m-d'), [['product_id' => $ids[1], 'quantity' => 1, 'unit_price' => 650000]], '', ['customer_id' => $cust, 'credit' => true]);
ExpenseModel::create('Transport', 200000, date('Y-m-d'), 'delivery');
echo "tenant {$t} user plan_crawl\n";
