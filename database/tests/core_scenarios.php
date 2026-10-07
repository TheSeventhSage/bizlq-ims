<?php
/**
 * Core gate: runs the shared bizlq/core test file from this app's vendored copy (phone, money and signing
 * vectors, the golden contracts, the circuit breaker). Fails if the vendored copy is damaged or if its
 * contents no longer match core.lock, so nobody can edit the vendored code in place.
 *
 *   php database/tests/core_scenarios.php
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }

$root = dirname(__DIR__, 2);
$lock = json_decode((string)file_get_contents($root . '/core.lock'), true);

// The vendored tree must hash to what core.lock says (same algorithm as bin/update-core.php).
$dest = $root . '/vendor/bizlq/core';
$hashes = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dest, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr(str_replace(DIRECTORY_SEPARATOR, '/', $f->getPathname()), strlen($dest) + 1);
    if ($f->isFile()) $hashes[$rel] = hash('sha256', str_replace("\r\n", "\n", (string)file_get_contents($f->getPathname())));
}
ksort($hashes);
$tree = hash('sha256', json_encode($hashes));
$intact = is_array($lock) && ($lock['tree'] ?? '') === $tree;
printf("  [%s] vendored core matches core.lock (%s %s)\n", $intact ? 'PASS' : 'FAIL', $lock['version'] ?? '?', substr($tree, 0, 12));
if (!$intact) {
    echo "\nFAILURES  vendor/bizlq/core was edited in place or core.lock is stale. Re-run bin/update-core.php.\n";
    http_response_code(1);
    exit(1);
}

// Then the core's own gate; its exit status is ours.
require $dest . '/tests/core_scenarios.php';
