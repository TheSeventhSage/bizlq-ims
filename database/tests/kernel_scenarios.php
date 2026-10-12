<?php
// Gate: the vendored core kernel suites (no database, then ims_test).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
$core = dirname(__DIR__, 2) . '/vendor/bizlq/core/tests';
$total = [0, 0];
foreach (['kernel_scenarios.php' => [], 'kernel_db_scenarios.php' => ['-d', 'auto_prepend_file=' . __DIR__ . '/_kernel_db_prepend.php']] as $suite => $extra) {
    $p = proc_open(array_merge([PHP_BINARY], $extra, ["{$core}/{$suite}"]), [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, getenv());
    $out = stream_get_contents($pipes[1]);
    $rc = proc_close($p);
    preg_match('/(\d+)\/(\d+) checks passed/', $out, $m);
    [$ok, $n] = $m ? [(int)$m[1], (int)$m[2]] : [0, 0];
    printf("  [%s] %s: %d/%d%s\n", $rc === 0 && $n > 0 && $ok === $n ? 'PASS' : 'FAIL', $suite, $ok, $n, $rc === 0 ? '' : "  - exit {$rc}");
    if ($rc !== 0) echo preg_replace('/^/m', '      ', implode("\n", array_slice(explode("\n", trim($out)), -12))) . "\n";
    $total[0] += $ok; $total[1] += $n;
}
printf("\n%s  %d/%d checks passed.\n", $total[0] === $total[1] && $total[1] > 0 ? 'ALL GREEN' : 'FAILURES', $total[0], $total[1]);
exit($total[0] === $total[1] && $total[1] > 0 ? 0 : 1);
