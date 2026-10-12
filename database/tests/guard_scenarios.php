<?php
// Gate: tests cannot reach the dev database or real outside services.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
// Runs a tiny script under a given environment; returns exit code and output.
function child(array $env, string $code): array
{
    $file = tempnam(sys_get_temp_dir(), 'grd') . '.php';
    file_put_contents($file, "<?php\n" . $code);
    $p = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, array_merge(getenv(), $env));
    $out = stream_get_contents($pipes[1]);
    $rc = proc_close($p);
    @unlink($file);
    return [$rc, preg_replace('/^.*Module "openssl" is already loaded.*$/m', '', $out)];
}
$boot = "define('IMS_NO_TENANT_SESSION', true); require " . var_export(__DIR__ . '/_test_bootstrap.php', true) . ";";

echo "\n=== G1: test database names ===\n";
foreach (['ims_db', 'ims_db_test2', 'crm_test', 'x_test;DROP', 'IMS_TEST', "ims_test\n", '_test'] as $name) {
    [$rc, $out] = child(['IMS_TEST_DB' => $name], $boot . " echo DB_NAME;");
    check('refused: ' . json_encode($name), $rc === 2 && str_contains($out, 'Refusing'), "exit {$rc}");
}
[$rc, $out] = child([], $boot . " echo Database::fetchValue('SELECT DATABASE()');");
check('default connects to ims_test', $rc === 0 && trim($out) === DB_NAME, trim($out));

echo "\n=== G2: order of loading ===\n";
[$rc] = child([], "require " . var_export(__DIR__ . '/../../config/config.php', true) . "; " . $boot);
check('config loaded first is refused', $rc === 2);
[$rc] = child([], "define('DB_NAME', 'ims_db'); " . $boot);
check('DB_NAME preset to the dev database is refused', $rc === 2);
[$rc] = child([], "define('IMS_TESTING', true); define('DB_NAME', 'ims_db'); define('IMS_NO_TENANT_SESSION', true); require " . var_export(__DIR__ . '/_test_bootstrap.php', true) . ";");
check('skipping the env file still refused by the connected-database check', $rc === 2);

echo "\n=== G3: outside services ===\n";
[$rc, $out] = child(['IMS_TEST_CRM_URL' => 'http://crm.bizlq.test'], $boot);
check('a real CRM address is refused', $rc === 2 && str_contains($out, 'CRM URL'));
[$rc] = child(['IMS_TEST_CRM_URL' => 'http://crm.invalid'], $boot . " echo CRM_URL;");
check('a .invalid CRM address is accepted', $rc === 0);
$threw = false;
try { Paystack::verify('ref_x'); } catch (RuntimeException $e) { $threw = str_contains($e->getMessage(), 'not reachable from tests'); }
check('Paystack calls throw under test', $threw);
$log = LOG_PATH . '/test-mail.log';
$before = is_file($log) ? filesize($log) : 0;
$sent = Mailer::sendRaw('guard@example.com', 'G', 'guard subject', '<p>x</p>', 'x');
clearstatcache();
check('mail goes to the test log, not SMTP', $sent && is_file($log) && filesize($log) > $before && str_contains((string)file_get_contents($log), 'guard subject'));

echo "\n=== G4: scoped database user (when configured) ===\n";
if (getenv('IMS_TEST_DB_USER')) {
    $denied = false;
    try { Database::fetchValue('SELECT COUNT(*) FROM ims_db.tenants'); } catch (PDOException $e) { $denied = true; }
    check('the test user cannot read the dev database', $denied);
} else {
    check('scoped test user not configured (IMS_TEST_DB_USER); see TESTING.md', true, 'skipped');
}

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
