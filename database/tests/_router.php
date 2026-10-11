<?php
// Router for php -S: Apache rewrites the test server would miss.
require_once __DIR__ . '/_test_env.php';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('#^/o/([a-z0-9-]{3,40})/?$#', $path, $m)) {
    $_GET['b'] = $m[1];
    chdir(__DIR__ . '/../../public');
    require __DIR__ . '/../../public/order.php';
    return true;
}
return false;
