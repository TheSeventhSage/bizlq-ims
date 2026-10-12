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
// Apache answers 404 here; php -S would fall back to index.php.
if ($path !== '/' && !is_file($public . $path) && !is_dir($public . $path)) {
    http_response_code(404);
    echo 'Not found';
    return true;
}
return false;
