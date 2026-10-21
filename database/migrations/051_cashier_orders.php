<?php
// 051: the built-in Cashier role may confirm online orders.
$perm = (int)$pdo->query("SELECT id FROM permissions WHERE `key` = 'orders.manage'")->fetchColumn();
$n = 0;
if ($perm) {
    $add = $pdo->prepare('INSERT IGNORE INTO role_permissions (tenant_id, role_id, permission_id) VALUES (?, ?, ?)');
    foreach ($pdo->query("SELECT tenant_id, id FROM roles WHERE is_system = 1 AND name = 'Cashier'")->fetchAll(PDO::FETCH_NUM) as [$tid, $rid]) { $add->execute([(int)$tid, (int)$rid, $perm]); $n += $add->rowCount(); }
}
echo "  051: orders.manage given to {$n} built-in Cashier role(s)\n";
