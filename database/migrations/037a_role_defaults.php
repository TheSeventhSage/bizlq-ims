<?php
// 037a: approved default roles for every business; custom roles keep their access.
$oldToNew = [
    'inventory.manage'  => ['stock.view', 'stock.adjust', 'stock.count', 'stock.receive'],
    'day.manage'        => ['day.open', 'day.close'],
    'products.manage'   => ['products.view', 'prices.manage'],
    'sales.record'      => ['customers.view', 'customers.create', 'credit.sell', 'cash.count'],
    'sales.void'        => ['returns.create'],
    'customers.manage'  => ['payments.record'],
    'purchasing.manage' => ['suppliers.manage'],
    'settings.manage'   => ['tax.manage', 'orders.settings'],
    'locations.manage'  => ['transfers.manage'],
    'financials.view'   => ['reports.view'],
];
$ids = $pdo->query('SELECT id, `key` FROM permissions')->fetchAll(PDO::FETCH_KEY_PAIR);
$byKey = array_flip($ids);
$grant = $pdo->prepare('INSERT IGNORE INTO role_permissions (tenant_id, role_id, permission_id) VALUES (?, ?, ?)');

$tenants = $pdo->query('SELECT id FROM tenants')->fetchAll(PDO::FETCH_COLUMN);
$custom = 0;
foreach ($tenants as $tid) {
    $tid = (int)$tid;
    RoleModel::ensureSystemRoles($tid);
    $roles = $pdo->prepare('SELECT id FROM roles WHERE tenant_id = ? AND is_system = 0');
    $roles->execute([$tid]);
    foreach ($roles->fetchAll(PDO::FETCH_COLUMN) as $rid) {
        $has = $pdo->prepare('SELECT p.`key` FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?');
        $has->execute([$rid]);
        foreach ($has->fetchAll(PDO::FETCH_COLUMN) as $old) {
            foreach ($oldToNew[$old] ?? [] as $new) if (isset($byKey[$new])) $grant->execute([$tid, (int)$rid, $byKey[$new]]);
        }
        $custom++;
    }
}
echo "  037a: default roles refreshed for " . count($tenants) . " business(es); {$custom} custom role(s) translated\n";
