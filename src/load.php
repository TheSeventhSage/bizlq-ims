<?php
// Load step: config, classes and error handling; sends nothing.
require_once __DIR__ . '/../config/config.php';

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
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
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
