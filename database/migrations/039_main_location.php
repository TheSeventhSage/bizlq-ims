<?php
// 039: every business gets one Main location; safe re-run.
$missing = $pdo->query('SELECT t.id FROM tenants t LEFT JOIN locations l ON l.tenant_id = t.id AND l.is_main = 1 WHERE l.id IS NULL')->fetchAll(PDO::FETCH_COLUMN);
$ins = $pdo->prepare("INSERT INTO locations (tenant_id, name, is_main, is_active) VALUES (?, 'Main', 1, 1)");
$promote = $pdo->prepare("UPDATE locations SET is_main = 1, is_active = 1 WHERE tenant_id = ? AND name = 'Main'");
foreach ($missing as $tid) { $promote->execute([(int)$tid]); if ($promote->rowCount() === 0) $ins->execute([(int)$tid]); }
echo '  039: Main location created for ' . count($missing) . " business(es)\n";
