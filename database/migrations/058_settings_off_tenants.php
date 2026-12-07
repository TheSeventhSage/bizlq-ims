<?php
// 058: four tenant columns move into tenant_settings, then drop.
$map = ['require_2fa' => ['security.require_2fa', 'bool'], 'cash_variance_threshold' => ['cash.variance_threshold', 'int'],
        'operating_mode' => ['day.mode', 'string'], 'vat_inclusive' => ['tax.vat_inclusive', 'bool']];
$have = array_column($pdo->query('SHOW COLUMNS FROM tenants')->fetchAll(PDO::FETCH_ASSOC), 'Field');
$cols = array_values(array_intersect(array_keys($map), $have));
if (!$cols) { echo "  058: settings columns already gone\n"; return; }
$put = $pdo->prepare('INSERT INTO tenant_settings (tenant_id, `key`, `value`, updated_by, updated_at) VALUES (?,?,?,NULL,NOW())
                      ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)');
$n = 0;
foreach ($pdo->query('SELECT id, `' . implode('`, `', $cols) . '` FROM tenants')->fetchAll(PDO::FETCH_ASSOC) as $t) {
    foreach ($cols as $col) {
        if ($t[$col] === null) continue;
        [$key, $type] = $map[$col];
        $v = match ($type) { 'bool' => (bool)(int)$t[$col], 'int' => (int)$t[$col], default => (string)$t[$col] };
        $put->execute([(int)$t['id'], $key, json_encode($v)]);
        $n++;
    }
}
$pdo->exec('ALTER TABLE tenants DROP COLUMN `' . implode('`, DROP COLUMN `', $cols) . '`');
echo "  058: {$n} setting value(s) copied; " . count($cols) . " tenant column(s) dropped\n";
