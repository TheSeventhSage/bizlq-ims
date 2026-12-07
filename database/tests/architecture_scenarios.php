<?php
// Gate: structural rules of the revamp (class map, one CSP, kernel reachable).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';
require_once __DIR__ . '/_test_server.php';

$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function head(int $port, string $path): array
{
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 20]);
    $raw = (string)curl_exec($ch);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $st = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    return [$st, substr($raw, 0, $hs), substr($raw, $hs)];
}

echo "\n=== A1: loading ===\n";
$p = proc_open([PHP_BINARY, __DIR__ . '/../tools/build_classmap.php', '--check'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
$out = stream_get_contents($pipes[1]); $rc = proc_close($p);
check('src/classmap.php matches the classes on disk', $rc === 0, trim(preg_replace('/^.*openssl.*$/m', '', $out)));
check('the old IMS Database class is gone; Database is the core class', (new ReflectionClass('Database'))->getName() === 'Bizlq\Core\Database');
check('models load on demand (no glob of every model)', !str_contains((string)file_get_contents(__DIR__ . '/../../src/load.php'), "glob("));
check('bootstrap sends nothing before load.php finishes', str_contains((string)file_get_contents(__DIR__ . '/../../src/bootstrap.php'), "require_once __DIR__ . '/load.php'"));

// New code returns Responses; the old exit-based helpers are banned there.
$banned = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../src/Modules', FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') continue;
    $code = (string)file_get_contents($f->getPathname());
    foreach (['/(?<![\w>:])redirect\(/', '/jsonResponse\(/', '/CSRF::require\(/', '/Permission::require\(/', '/\bexit\b/', '/\bdie\(/', '/\$_SESSION/', '/Tenant::id\(/', '/(?<![\w>:])date\(/', '/\btime\(\)/'] as $re) {
        if (preg_match($re, $code)) $banned[] = basename($f->getPathname()) . ' ' . trim($re, '/');
    }
}
check('new modules use no exits, session globals, Tenant::id or PHP clocks', !$banned, implode('; ', $banned));
$writers = [];
foreach ([__DIR__ . '/../../src', __DIR__ . '/../../public'] as $root) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php' || str_contains(strtr($f->getPathname(), '\\', '/'), 'Modules/Stock/')) continue;
        if (preg_match('/(INSERT\s+(IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|DELETE\s+\w+\s+FROM)\s+`?(inventory|stock_movements|stock_by_location)\b/i', (string)file_get_contents($f->getPathname()))) $writers[] = basename($f->getPathname());
    }
}
check('only the Stock module writes the stock tables', !$writers, implode(', ', $writers));
$ledgerWriters = [];
foreach ([__DIR__ . '/../../src', __DIR__ . '/../../public'] as $root) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php' || str_contains(strtr($f->getPathname(), '\\', '/'), 'Modules/Finance/')) continue;
        if (preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+`?(financial_ledger|document_sequences)\b/i', (string)file_get_contents($f->getPathname()))) $ledgerWriters[] = basename($f->getPathname());
    }
}
check('only the Finance module writes the ledger and sequences', !$ledgerWriters, implode(', ', $ledgerWriters));

// A real call to Auth::require() (not SuperAdminAuth, not a comment).
function calls_auth_require(string $code): bool
{
    $t = token_get_all($code);
    for ($i = 0, $n = count($t); $i < $n - 2; $i++) {
        if (is_array($t[$i]) && $t[$i][0] === T_STRING && $t[$i][1] === 'Auth' && is_array($t[$i + 1]) && $t[$i + 1][0] === T_DOUBLE_COLON
            && is_array($t[$i + 2]) && strcasecmp($t[$i + 2][1], 'require') === 0) return true;
    }
    return false;
}
$public = realpath(__DIR__ . '/../../public');
$callers = $loose = [];
// Pages still served directly; everything else goes through the kernel.
$direct = ['app.php', 'landing.php', 'health.php', 'brand_css.php', 'order.php', 'products.php', 'categories.php', 'locations.php', 'tax_classes.php'];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($public, FilesystemIterator::SKIP_DOTS)) as $f) {
    if ($f->getExtension() !== 'php') continue;
    $key = str_replace('\\', '/', substr($f->getPathname(), strlen($public) + 1));
    if (calls_auth_require((string)file_get_contents($f->getPathname()))) $callers[] = $key;
    if (!str_contains($key, '/') && !in_array($key, $direct, true)) $loose[] = $key;
}
check('no page calls the old Auth::require', !$callers && !method_exists('Auth', 'require'), implode(', ', $callers));
check('no new page is served outside the kernel', !$loose, implode(', ', $loose));

echo "\n=== A2: one security policy per response ===\n";
[$proc, $port] = startTestServer();
check('test server started', $port > 0);
foreach (['/login.php' => 'sign-in page', '/_kernel/ping' => 'routed page', '/no-such-page' => 'kernel 404', '/o/no-such-shop' => 'order route'] as $path => $label) {
    [$st, $h] = head($port, $path);
    $n = preg_match_all('/^content-security-policy:/mi', $h);
    check("{$label} {$path} sends exactly one CSP header", $n === 1, "status {$st}, {$n} header(s)");
}
[$st, $h, $body] = head($port, '/_kernel/ping');
check('the kernel answers through the front controller', $st === 200 && str_contains($body, '"kernel":"ims"'));
check('a routed page has no unsafe-inline styles', (bool)preg_match("/^content-security-policy:.*style-src 'self';/mi", $h));
[$st] = head($port, '/no-such-page');
check('an unknown path is a 404 from the kernel', $st === 404);
stopTestServer($proc);

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? 'ALL GREEN' : 'FAILURES', $passed, $total);
exit($passed === $total ? 0 : 1);
