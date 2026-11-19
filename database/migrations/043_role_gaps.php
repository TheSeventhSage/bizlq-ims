<?php
// 043: custom till roles keep pages; legacy owners become Owner.
$byKey = array_flip($pdo->query('SELECT id, `key` FROM permissions')->fetchAll(PDO::FETCH_KEY_PAIR));
$grant = $pdo->prepare('INSERT IGNORE INTO role_permissions (tenant_id, role_id, permission_id) VALUES (?, ?, ?)');
$till = $pdo->query("SELECT DISTINCT r.tenant_id, r.id FROM roles r JOIN role_permissions rp ON rp.role_id = r.id JOIN permissions p ON p.id = rp.permission_id
                     WHERE r.is_system = 0 AND p.`key` = 'sales.record'")->fetchAll(PDO::FETCH_NUM);
foreach ($till as [$tid, $rid]) foreach (['products.view', 'stock.view', 'orders.manage'] as $k) if (isset($byKey[$k])) $grant->execute([(int)$tid, (int)$rid, $byKey[$k]]);
$hasRole = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
$owners = !$hasRole ? 0 : $pdo->exec("UPDATE users u JOIN roles r ON r.tenant_id = u.tenant_id AND r.name = 'Owner' AND r.is_system = 1
                      SET u.role_id = r.id WHERE u.role = 'tenant_admin' AND u.role_id IS NULL");
echo '  043: ' . count($till) . " custom till role(s) kept their pages; {$owners} legacy owner(s) given the Owner role\n";
