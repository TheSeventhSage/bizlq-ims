<?php
declare(strict_types=1);

/**
 * Autoloader for the BIZLQ core package: no Composer needed on the server. Require this one file and the
 * Bizlq\Core\* classes load on demand.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Bizlq\\Core\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) require $file;
});
