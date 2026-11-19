<?php
// 054: owners are known by the Owner role; drop users.role.
if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch()) { echo "  054: users.role already gone\n"; return; }
$n = 0;
foreach ($pdo->query("SELECT DISTINCT tenant_id FROM users WHERE role = 'tenant_admin'")->fetchAll(PDO::FETCH_COLUMN) as $tid) {
    $owner = RoleModel::ensureSystemRoles((int)$tid)['Owner'];
    $n += $pdo->exec("UPDATE users SET role_id = {$owner} WHERE tenant_id = " . (int)$tid . " AND role = 'tenant_admin'");
}
$pdo->exec('ALTER TABLE users DROP COLUMN role');
echo "  054: {$n} founder(s) confirmed as Owner; users.role dropped\n";
