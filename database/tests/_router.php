<?php
// Router for php -S: Apache rewrites the test server would miss.
require_once __DIR__ . '/_test_env.php';
header('X-IMS-Test-DB: ' . DB_NAME);
$public = realpath(__DIR__ . '/../../public');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/o/([a-z0-9-]{3,40})/?$#', $path, $m)) {
    $_GET['b'] = $m[1];
    chdir($public);
    require $public . '/order.php';
    return true;
}
// Same as Apache: unknown paths go to the kernel front controller.
if ($path !== '/' && !is_file($public . $path) && !is_dir($public . $path)) {
    chdir($public);
    require $public . '/app.php';
    return true;
}
return false;
