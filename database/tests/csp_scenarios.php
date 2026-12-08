<?php
/**
 * CSP gate (Phase 10 hardening): the source tree must stay compatible with a Content-Security-Policy
 * that forbids inline event handlers, un-nonced inline scripts and eval.
 *
 * Static lint over every PHP view and JS asset. It cannot replace a browser (see
 * database/tools/browser/csp_check.js, which proves enforcement and Alpine behaviour for real), but it
 * stops the common regressions on every push: a new `onclick=`, an inline <script> without a nonce,
 * `unsafe-inline` or `unsafe-eval` sneaking back into the policy, the standard (eval-based) Alpine
 * build being loaded, or Alpine expressions the CSP build cannot evaluate.
 *
 *   php database/tests/csp_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

$root = dirname(__DIR__, 2);
$results = [];
function check(string $name, bool $ok, string $detail = ''): void {
    global $results; $results[] = compact('name', 'ok', 'detail');
    printf("  [%s] %s%s\n", $ok ? 'PASS' : 'FAIL', $name, $detail !== '' ? "  - {$detail}" : '');
}
function files(string $dir, string $ext): array {
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if ($f->isFile() && substr($f->getFilename(), -strlen($ext)) === $ext) $out[] = $f->getPathname();
    return $out;
}
$rel = fn(string $p) => str_replace(DIRECTORY_SEPARATOR, '/', substr($p, strlen($root) + 1));

$views = array_merge(files("$root/public", '.php'), files("$root/src/Views", '.php'));

echo "\n=== A: no inline event handlers, every inline script is nonced ===\n";
$handlers = []; $bare = [];
foreach ($views as $f) {
    $s = file_get_contents($f);
    if (preg_match_all('/\s(on(?:click|change|submit|input|keyup|keydown|keypress|blur|focus|load|error|mouseover|mouseout|dblclick))\s*=/i', $s, $m)) {
        $handlers[] = $rel($f) . ':' . implode(',', array_unique($m[1]));
    }
    // an inline script block (one without src) must carry a nonce attribute
    if (preg_match_all('/<script(?![^>]*\ssrc=)(?![^>]*nonce=)[^>]*>/i', $s, $m)) $bare[] = $rel($f);
}
check('no inline on* handlers in any view', !$handlers, implode('; ', $handlers));
check('every inline <script> block has a nonce', !$bare, implode('; ', $bare));

echo "\n=== B: the policy and the assets ===\n";
$boot = file_get_contents("$root/src/bootstrap.php");
$helpers = file_get_contents("$root/src/Helpers/helpers.php");
check("bootstrap sends a script-src with a nonce", str_contains($boot, 'csp_send();') && (bool)preg_match("/script-src 'self' 'nonce-/", $helpers));
$loose = array_filter(array_merge(glob("$root/frontend/*/*.php"), glob("$root/frontend/*/*/*.php"), glob("$root/public/*.php"), glob("$root/src/*/*.php")), fn($f) => str_contains(file_get_contents($f), 'csp_send(true)'));
check("old pages forbid inline styles; only the printable document allows them",
    str_contains($helpers, "(\$inlineStyles ? \" 'unsafe-inline'\" : '')") && !str_contains($boot, 'unsafe-inline')
    && array_map('basename', array_values($loose)) === ['document.php'], implode(', ', array_map('basename', $loose)));
check("script-src never allows unsafe-inline or unsafe-eval", !preg_match("/script-src[^\"']*'unsafe-(inline|eval)'/", $boot));
check('the CSP is sent in every environment, not only production', !preg_match('/APP_ENV\s*===\s*.production.\)\s*\{[^}]*Content-Security-Policy/s', $boot));
$stdAlpine = [];
foreach ($views as $f) if (strpos(file_get_contents($f), 'vendor/alpine.min.js') !== false) $stdAlpine[] = $rel($f);
check('no page loads the eval-based standard Alpine build', !$stdAlpine, implode('; ', $stdAlpine));
check('the CSP build of Alpine is vendored', is_file("$root/public/assets/vendor/alpine.csp.min.js") && !is_file("$root/public/assets/vendor/alpine.min.js"));
check('ui.js and components.js exist', is_file("$root/public/assets/js/ui.js") && is_file("$root/public/assets/js/components.js"));

echo "\n=== C: Alpine expressions the CSP build can evaluate ===\n";
$bad = [];
foreach ($views as $f) {
    $s = file_get_contents($f);
    // attribute values of Alpine directives (x-*, @event, :bind)
    if (!preg_match_all('/(?<![\w-])((?:x-(?:data|init|show|text|html|if|effect|model|bind:[\w-]+|on:[\w.-]+)|@[\w.:-]+|:[a-z][\w-]*))="([^"]*)"/', $s, $m, PREG_SET_ORDER)) continue;
    foreach ($m as [$all, $attr, $expr]) {
        $e = html_entity_decode($expr);
        if ($e === '' || strpos($e, '<?') !== false && !preg_match('/^[^<]*$/', preg_replace('/<\?=.*?\?>/s', '0', $e))) continue;
        $e = preg_replace('/<\?=.*?\?>/s', '0', $e);
        if (strpos($attr, 'x-for') === 0 || $attr === 'x-transition') continue;
        $why = null;
        if (strpos($e, '=>') !== false) $why = 'arrow function';
        elseif (preg_match('/`/', $e)) $why = 'template literal';
        elseif (preg_match('/^\s*if\s*\(/', $e)) $why = 'if statement';
        elseif (preg_match('/;\s*\S/', $e)) $why = 'multiple statements';
        elseif (preg_match('/\bfunction\b|\bnew\s+\w/', $e)) $why = 'function/new';
        elseif ($attr === 'x-data' && preg_match('/\w+\s*\([^)]*\)\s*\{/', $e)) $why = 'method defined in x-data (register a component)';
        if ($why) $bad[] = $rel($f) . ": {$attr}=\"" . substr($e, 0, 50) . "\" ({$why})";
    }
}
check('no Alpine attribute uses syntax the CSP build rejects', !$bad, implode(' | ', array_slice($bad, 0, 5)));

// The confirm dialog is built in JS, so Tailwind cannot see its classes.
$css = (string)@file_get_contents($root . '/public/assets/vendor/app.css');
preg_match_all("/className = '([^']+)'/", (string)file_get_contents($root . '/public/assets/js/ui.js'), $m);
$missing = array_values(array_filter(array_unique(preg_split('/\s+/', implode(' ', $m[1]))), fn($c) => !str_contains($css, '.' . $c)));
check('every class the in-app dialog uses is styled in app.css', $m[1] && !$missing, implode(', ', $missing));

$passed = count(array_filter($results, fn($r) => $r['ok'])); $total = count($results);
printf("\n%s  %d/%d checks passed.\n", $passed === $total ? '✅ ALL GREEN' : '❌ FAILURES', $passed, $total);
if ($passed !== $total) { http_response_code(1); exit(1); }
