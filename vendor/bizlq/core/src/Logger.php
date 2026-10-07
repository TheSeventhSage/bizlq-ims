<?php

namespace Bizlq\Core;

/**
 * Logger - writes to LOG_PATH/app.log (LOG_PATH comes from the app's config.php; falls back to the system temp folder).
 */
class Logger
{
    public static function error(string $msg): void   { self::write('ERROR', $msg); }
    public static function warning(string $msg): void { self::write('WARNING', $msg); }
    public static function info(string $msg): void    { self::write('INFO', $msg); }

    private static function write(string $level, string $msg): void
    {
        $dir = defined('LOG_PATH') ? LOG_PATH : sys_get_temp_dir() . '/bizlq-logs';
        if (!is_dir($dir)) { @mkdir($dir, 0775, true); }

        $ctx = '';
        if (PHP_SAPI !== 'cli') {
            $uri = $_SERVER['REQUEST_URI'] ?? '';
            $tid = $_SESSION['tenant_id'] ?? '-';
            $ctx = " [tenant:{$tid}] [{$uri}]";
        }
        $line = sprintf("[%s] [%s]%s %s\n", date('Y-m-d H:i:s'), $level, $ctx, $msg);
        @file_put_contents($dir . '/app.log', $line, FILE_APPEND | LOCK_EX);
    }
}
