<?php
// 053: drop the naira copies kept by 024 once kobo values match.
$db = $pdo->query('SELECT DATABASE()')->fetchColumn();
$cols = $pdo->query("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = " . $pdo->quote($db)
    . " AND column_name LIKE '%\\_legacy\\_naira' ORDER BY table_name, column_name")->fetchAll(PDO::FETCH_NUM);
foreach ($cols as [$t, $c]) {
    $k = substr($c, 0, -strlen('_legacy_naira'));
    $bad = (int)$pdo->query("SELECT COUNT(*) FROM `{$t}` WHERE `{$c}` IS NOT NULL AND `{$k}` <> ROUND(`{$c}` * 100)")->fetchColumn();
    if ($bad) throw new RuntimeException("053: {$t}.{$k} differs from its naira copy on {$bad} row(s); nothing dropped.");
}
$byTable = [];
foreach ($cols as [$t, $c]) $byTable[$t][] = "DROP COLUMN `{$c}`";
foreach ($byTable as $t => $drops) $pdo->exec("ALTER TABLE `{$t}` " . implode(', ', $drops));
echo '  053: dropped ' . count($cols) . " naira copy column(s)\n";
