<?php
// Measures server time per page over warm runs against the large data set (ims_perf_test only).
// Usage: IMS_TEST_DB=ims_perf_test IMS_GUARD_DB=ims_perf_noguard php database/tools/speed_check.php [runs]
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
putenv('IMS_TEST_DB=' . (getenv('IMS_TEST_DB') ?: 'ims_perf_test'));
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../tests/_test_bootstrap.php';
require_once __DIR__ . '/../tests/_http.php';

$runs = (int)($argv[1] ?? 20);
$heavy = Database::fetchOne("SELECT u.username, u.tenant_id FROM users u JOIN tenants t ON t.id = u.tenant_id ORDER BY (SELECT COUNT(*) FROM sales s WHERE s.tenant_id = t.id) DESC LIMIT 1");
echo "Business #{$heavy['tenant_id']}: " . Database::fetchValue('SELECT COUNT(*) FROM products WHERE tenant_id = ?', [$heavy['tenant_id']]) . ' products, '
   . Database::fetchValue('SELECT COUNT(*) FROM sales WHERE tenant_id = ?', [$heavy['tenant_id']]) . " sales\n";
Database::query('DELETE FROM rate_limits');
[$proc, $port] = startTestServer();
$jar = login($port, $heavy['username'], 'perfpass123');
$year = date('Y-m-d', strtotime('-365 days')); $today = date('Y-m-d');
$pages = [
    'ordinary' => ['/index.php', '/products', '/categories', '/inventory.php', '/sales.php', '/movements.php', '/customers.php', '/expenses.php', '/purchase_orders.php', '/returns.php', '/locations'],
    'reports'  => ["/reports.php?report=sales&from={$year}&to={$today}", "/analytics.php?from={$year}&to={$today}", "/financial.php?from={$year}&to={$today}", "/vat_report.php?from={$year}&to={$today}"],
    'export'   => ['/products/export', '/inventory.php?export=csv', "/reports.php?report=sales&from={$year}&to={$today}&export=1"],
];
$budget = ['ordinary' => [300, 500], 'reports' => [1000, 1000], 'export' => [500, 500]];
foreach ($pages as $kind => $list) {
    foreach ($list as $path) {
        $t = [];
        for ($i = 0; $i < $runs + 1; $i++) {
            $ch = curl_init("http://127.0.0.1:{$port}{$path}");
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 120, CURLOPT_COOKIEFILE => $jar, CURLOPT_COOKIEJAR => $jar]);
            curl_exec($ch);
            $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $ms = $kind === 'export' ? curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000 : curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000;
            unset($ch);
            if ($i > 0) $t[] = $ms;   // the first run warms the caches
        }
        sort($t);
        $med = $t[(int)(count($t) / 2)]; $p95 = $t[(int)floor(count($t) * 0.95) - 1];
        [$bm, $bp] = $budget[$kind];
        printf("%-9s %-62s status %d  median %6.0f ms  p95 %6.0f ms  %s\n", $kind, $path, $st, $med, $p95, ($med <= $bm && $p95 <= $bp) ? 'within budget' : 'OVER budget');
    }
}
stopTestServer($proc);
