<?php
// Closes yesterday, opens today; run_jobs.php also does this.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require_once __DIR__ . '/../../src/load.php';

$today = date('Y-m-d');
$n = 0;
foreach (Database::fetchAll("SELECT id FROM tenants WHERE operating_mode = 'auto'") as $t) {
    try { Ims\Modules\Day\Day::rollover((int)$t['id'], $today); $n++; }
    catch (Throwable $e) { Logger::error('Day rollover failed for business ' . $t['id'] . ': ' . $e->getMessage()); }
}
echo "Days rolled over for {$n} business(es) on {$today}.\n";
