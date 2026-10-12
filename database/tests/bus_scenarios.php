<?php
// Gate: the event bus, the feed outbox and the job registry.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
putenv('IMS_TEST_INTEGRATION=1');
require_once __DIR__ . '/_integration_prepend.php';
require_once __DIR__ . '/_test_bootstrap.php';

use Ims\Kernel\Bus;
use Ims\Modules\Platform\Events\{CustomerSaved, SaleRecorded};
use Ims\Modules\Platform\Jobs;

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
$made = [];
register_shutdown_function(function () use (&$made) {
    foreach ($made as $t) foreach (['integration_feed', 'tenants'] as $tbl) {
        try { Database::query("DELETE FROM `{$tbl}` WHERE " . ($tbl === 'tenants' ? 'id' : 'tenant_id') . ' = ?', [$t]); } catch (Throwable) {}
    }
});
function business(bool $syncOn): int
{
    global $made;
    Database::query("INSERT INTO tenants (business_name, email, plan, plan_source, tier, crm_enabled) VALUES ('__BUS__', ?, 'pro', 'override', 'smb', ?)", ['bus' . uniqid() . '@bizlq.local', $syncOn ? 1 : 0]);
    return $made[] = (int)Database::lastInsertId();
}
$pointers = fn(int $t) => (int)Database::fetchValue('SELECT COUNT(*) FROM integration_feed WHERE tenant_id = ?', [$t]);

echo "\n=== B1: feed outbox ===\n";
$on = business(true); $off = business(false);
Crm::flush();
Database::transaction(function () use ($on) { Bus::dispatch(new SaleRecorded($on, 101)); Bus::dispatch(new CustomerSaved($on, 7)); });
check('a committed change writes its feed pointers (sale and customer)', $pointers($on) === 2);
try { Database::transaction(function () use ($on) { Bus::dispatch(new SaleRecorded($on, 102)); throw new RuntimeException('the sale fails'); }); } catch (RuntimeException) {}
check('a rolled-back change leaves no pointer (outbox in the same transaction)', $pointers($on) === 2);
Database::transaction(function () use ($off) { Bus::dispatch(new SaleRecorded($off, 103)); });
check('a business with Customer sync off gets no pointer', $pointers($off) === 0);

echo "\n=== B2: job registry ===\n";
$log = LOG_PATH . '/test-mail.log';
$before = is_file($log) ? filesize($log) : 0;
$ok = JobModel::run(['type' => 'email', 'payload' => json_encode(['to' => 'jobs@example.com', 'to_name' => 'J', 'subject' => 'registry probe', 'html' => '<p>x</p>', 'text' => 'x'])]);
clearstatcache();
check('the email job still runs through the registry', $ok && filesize($log) > $before);
check('an unknown job type fails cleanly', JobModel::run(['type' => 'nope', 'payload' => '{}']) === false);
Jobs::register('probe', fn(array $p) => ($p['n'] ?? 0) === 3);
check('a module can register its own job type', Jobs::run('probe', ['n' => 3]) && !Jobs::run('probe', ['n' => 1]));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
