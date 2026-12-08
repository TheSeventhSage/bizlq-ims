<?php
// Rebuilds the test database from migrations, then runs every gate.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require __DIR__ . '/_test_env.php';
require __DIR__ . '/../../config/config.php';

const GATES = ['guard', 'golden', 'architecture', 'settings', 'bus', 'pricing', 'tax', 'locmod', 'catalog', 'wavea', 'costing', 'finance', 'day', 'returnsmod', 'salesmod', 'wavef', 'robust', 'crmside', 'wavec', 'reports', 'integrity', 'tier_upgrade', 'rbac', 'billing', 'purchasing', 'location', 'customer', 'returns_tax', 'uom_batch', 'cashup',
               'platform', 'reliability', 'money', 'csp', 'twofactor', 'core', 'kernel', 'integration', 'integration_off', 'sso', 'lookup', 'order', 'movements', 'owner1', 'owner2', 'pages', 'holding', 'serials'];
const GATES_ON = ['integrity', 'tier_upgrade', 'rbac', 'billing', 'purchasing', 'location', 'customer', 'returns_tax', 'uom_batch', 'cashup',
                  'platform', 'reliability', 'money', 'twofactor'];
$opts = getopt('', ['only:', 'plan', 'no-reset'], $rest);
if ($rest < count($argv)) { fwrite(STDERR, 'Unknown argument: ' . implode(' ', array_slice($argv, $rest)) . "\n"); exit(2); }
$only = isset($opts['only']) ? explode(',', $opts['only']) : null;
if ($only && ($bad = array_diff($only, GATES))) { fwrite(STDERR, 'Unknown gate: ' . implode(', ', $bad) . "\n"); exit(2); }

// One pipe for both streams: no deadlock on a noisy child.
function run(array $cmd, array $env = []): array
{
    $p = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, null, array_merge(getenv(), $env));
    $out = stream_get_contents($pipes[1]);
    return [proc_close($p), $out];
}

// Tripwire: dev data and schema must be identical after the run.
function devFingerprint(): ?string
{
    $guard = getenv('IMS_GUARD_DB') ?: 'ims_db';
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $q = $pdo->quote($guard);
    $tables = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = {$q} AND table_type = 'BASE TABLE'
                           AND table_name NOT IN ('integration_nonces', 'integration_state', 'rate_limits', 'sso_codes', 'sso_sessions') ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
    if (!$tables) return null;
    $rows = $pdo->query('CHECKSUM TABLE ' . implode(',', array_map(fn($t) => "`{$guard}`.`{$t}`", $tables)))->fetchAll(PDO::FETCH_NUM);
    $schema = [];
    foreach ([
        "SELECT table_name, table_type, auto_increment FROM information_schema.tables WHERE table_schema = {$q} AND table_name NOT IN ('integration_nonces', 'integration_state', 'rate_limits', 'sso_codes', 'sso_sessions') ORDER BY 1",
        "SELECT table_name, column_name, column_type, is_nullable, column_default, extra FROM information_schema.columns WHERE table_schema = {$q} ORDER BY 1, ordinal_position",
        "SELECT table_name, index_name, seq_in_index, column_name, non_unique FROM information_schema.statistics WHERE table_schema = {$q} ORDER BY 1, 2, 3",
        "SELECT trigger_name, action_statement FROM information_schema.triggers WHERE trigger_schema = {$q} ORDER BY 1",
        "SELECT table_name, view_definition FROM information_schema.views WHERE table_schema = {$q} ORDER BY 1",
        "SELECT routine_name, routine_definition FROM information_schema.routines WHERE routine_schema = {$q} ORDER BY 1",
    ] as $sql) $schema[] = $pdo->query($sql)->fetchAll(PDO::FETCH_NUM);
    return md5(json_encode([$rows, $schema]));
}
$devBefore = devFingerprint();
if ($devBefore === null) echo 'Tripwire skipped: guard database ' . (getenv('IMS_GUARD_DB') ?: 'ims_db') . " not found.\n";

if (!isset($opts['no-reset'])) {
    $pdo = new PDO('mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('DROP DATABASE IF EXISTS `' . DB_NAME . '`');
    $pdo->exec('CREATE DATABASE `' . DB_NAME . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    [$code, $out] = run([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/_integration_prepend.php', __DIR__ . '/../migrate.php']);
    echo "Rebuilt " . DB_NAME . " from migrations (exit {$code}).\n";
    if ($code !== 0) { echo $out; exit(1); }
}

$failed = [];
$total = [0, 0];
// A suite passes only with exit 0, at least one check, and all checks passing.
$pass = function (string $label, string $suite, array $env, array $extra = []) use (&$failed, &$total) {
    $t0 = microtime(true);
    [$code, $out] = run(array_merge([PHP_BINARY], $extra, [__DIR__ . "/{$suite}_scenarios.php"]), $env);
    preg_match_all('/(\d+)\s*\/\s*(\d+) checks/', $out, $m);
    [$p, $n] = $m[1] ? [(int)end($m[1]), (int)end($m[2])] : [0, 0];
    $ok = $code === 0 && $n > 0 && $p === $n;
    $total[0] += $p; $total[1] += $n;
    printf("  %-28s %s  %4d/%-4d  %.1fs\n", $label, $ok ? 'ok  ' : 'FAIL', $p, $n, microtime(true) - $t0);
    if (!$ok) { $failed[] = $label; echo preg_replace('/^/m', '      ', implode("\n", array_slice(explode("\n", trim($out)), -15))) . "\n"; }
};

echo "Gates, integration off:\n";
foreach (GATES as $g) if (!$only || in_array($g, $only, true)) $pass($g, $g, []);
echo "Gates, integration on:\n";
foreach (GATES_ON as $g) if (!$only || in_array($g, $only, true))
    $pass("{$g} (on)", $g, ['IMS_TEST_INTEGRATION' => '1'], ['-d', 'auto_prepend_file=' . __DIR__ . '/_integration_prepend.php']);

if (isset($opts['plan'])) {
    echo "Plan suites (record only, failures are findings):\n";
    foreach (glob(__DIR__ . '/plan/plan_*.php') as $f) {
        [$code, $out] = run([PHP_BINARY, $f], ['PLAN_RUN' => getenv('PLAN_RUN') ?: 'gate', 'IMS_TEST_INTEGRATION' => '1']);
        printf("  %-28s %d pass %d fail %d blocked\n", basename($f, '.php'), preg_match_all('/\[PASS\]/', $out), preg_match_all('/\[FAIL\]/', $out), preg_match_all('/\[BLOCKED\]/', $out));
    }
}

printf("\nChecks: %d of %d pass.\n", $total[0], $total[1]);
if ($devBefore !== null) {
    $same = devFingerprint() === $devBefore;
    echo $same ? "Dev database untouched (data and schema fingerprint identical).\n" : "DEV DATABASE CHANGED DURING THE RUN.\n";
    if (!$same) $failed[] = 'dev database tripwire';
}
if ($total[1] === 0) $failed[] = 'no checks ran';
echo $failed ? "\nFAILED: " . implode(', ', $failed) . "\n" : "\nALL GREEN\n";
exit($failed ? 1 : 0);
