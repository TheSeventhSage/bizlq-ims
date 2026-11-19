<?php
// Load step: config, classes and error handling; sends nothing.
// A script started for tests but without the test guard would hit dev data.
if (getenv('IMS_TEST_DB') && !defined('IMS_TESTING')) {
    fwrite(STDERR, "Refusing to run: IMS_TEST_DB is set but this script does not load the test environment.\n");
    exit(2);
}
// A PHP without the MySQL driver cannot run this app; say which one to use.
if (!extension_loaded('pdo_mysql')) {
    $msg = 'This PHP (' . PHP_BINARY . ') has no MySQL driver (pdo_mysql). Use the XAMPP PHP: C:/xampp/php/php.exe';
    if (PHP_SAPI === 'cli') { fwrite(STDERR, $msg . PHP_EOL); exit(1); }
    http_response_code(500); exit($msg);
}
require_once __DIR__ . '/../config/config.php';
defined('FRONTEND_PATH') || define('FRONTEND_PATH', dirname(__DIR__) . '/frontend');

if (is_file(__DIR__ . '/../vendor/autoload.php')) require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/Helpers/core_aliases.php';
require_once __DIR__ . '/Helpers/helpers.php';

// Helpers and models load on first use from the generated class map.
spl_autoload_register(static function (string $class): void {
    static $map = null;
    $map ??= require __DIR__ . '/classmap.php';
    if (isset($map[$class])) require_once __DIR__ . '/' . $map[$class];
});
// New code: Ims\Kernel\ImsApp lives in src/Kernel/ImsApp.php.
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Ims\\')) return;
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) require_once $file;
});

// Per-request caches are cleared whenever a new request context starts.
Bizlq\Core\Kernel\Reset::register('permission', static fn() => Permission::flush());
Bizlq\Core\Kernel\Reset::register('crm', static fn() => Crm::flush());

// One place that logs every error, exception and fatal (NFR-MAINT-02).
if (!is_dir(LOG_PATH)) { @mkdir(LOG_PATH, 0775, true); }
ini_set('log_errors', '1');
ini_set('error_log', LOG_PATH . '/php_error.log');

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) return false;
    $names = [E_WARNING => 'WARNING', E_NOTICE => 'NOTICE', E_DEPRECATED => 'DEPRECATED',
              E_USER_ERROR => 'ERROR', E_USER_WARNING => 'WARNING', E_USER_NOTICE => 'NOTICE',
              E_STRICT => 'NOTICE', E_RECOVERABLE_ERROR => 'ERROR'];
    Logger::error(sprintf('PHP %s: %s in %s:%d', $names[$severity] ?? $severity, $message, $file, $line));
    return false;
});

set_exception_handler(function (Throwable $e): void {
    Logger::error(sprintf('Uncaught %s: %s in %s:%d', get_class($e), $e->getMessage(), $e->getFile(), $e->getLine()));
    // Cron and deploy steps must see a failure, not exit 0.
    if (PHP_SAPI === 'cli') { fwrite(STDERR, get_class($e) . ': ' . $e->getMessage() . "\n"); exit(255); }
    if (!headers_sent()) {
        http_response_code(500);
        if (defined('APP_ENV') && APP_ENV !== 'development') echo 'An unexpected error occurred. Please try again.';
    }
});

register_shutdown_function(function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
        Logger::error(sprintf('FATAL %s: %s in %s:%d', $err['type'], $err['message'], $err['file'], $err['line']));
    }
});

// A web request stops with a clear page if migrations are pending.
if (PHP_SAPI !== 'cli') SchemaGuard::check();

// Query values are single strings; a tampered list becomes empty.
if (PHP_SAPI !== 'cli') $_GET = array_map(fn($v) => is_array($v) ? '' : $v, $_GET);
