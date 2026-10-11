<?php
/**
 * Start the IMS on PHP's built-in web server for the HTTP gates, on a random port, with the integration constants
 * from _integration_prepend.php. Returns [process, port]; stop it with stopTestServer().
 */
function startTestServer(array $env = []): array
{
    $port = random_int(20000, 40000);
    $proc = proc_open(
        [PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/_integration_prepend.php', '-S', "127.0.0.1:{$port}", '-t', realpath(__DIR__ . '/../../public'), __DIR__ . '/_router.php'],
        [0 => ['pipe', 'r'], 1 => ['file', sys_get_temp_dir() . '/ims-test-server.out', 'w'], 2 => ['file', sys_get_temp_dir() . '/ims-test-server.err', 'w']],
        $pipes, null, array_merge($_ENV, getenv() ?: [], $env)
    );
    for ($i = 0, $up = false; $i < 50 && !$up; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if ($fp) { fclose($fp); $up = true; } else usleep(100000);
    }
    return [$proc, $up ? $port : 0];
}

function stopTestServer($proc): void
{
    if (is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
}
