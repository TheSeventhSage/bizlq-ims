<?php
// Serves the app on the test database for browser tools.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
require __DIR__ . '/_test_env.php';
$port = (int)($argv[1] ?? 8090);
$base = "http://127.0.0.1:{$port}";
echo "Serving " . DB_NAME . " at {$base} (Ctrl+C to stop). Browser tools: set IMS_BASE={$base}\n";
$env = array_merge(getenv(), ['IMS_TEST_BASE_URL' => $base]);
$p = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/_integration_prepend.php', '-S', "127.0.0.1:{$port}",
                '-t', realpath(__DIR__ . '/../../public'), __DIR__ . '/_router.php'], [STDIN, STDOUT, STDERR], $pipes, null, $env);
exit(proc_close($p));
