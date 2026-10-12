<?php
declare(strict_types=1);

namespace Ims\Modules\Platform;

// Background job types and their handlers; modules register their own.
final class Jobs
{
    /** @var array<string, callable(array):bool> */
    private static array $handlers = [];

    public static function register(string $type, callable $handler): void { self::$handlers[$type] = $handler; }

    public static function has(string $type): bool { self::boot(); return isset(self::$handlers[$type]); }

    public static function run(string $type, array $payload): bool
    {
        self::boot();
        if (!isset(self::$handlers[$type])) { \Logger::error('Unknown job type: ' . $type); return false; }
        return (bool)(self::$handlers[$type])($payload);
    }

    private static function boot(): void
    {
        if (isset(self::$handlers['email'])) return;
        self::register('email', fn(array $p) => \Mailer::sendRaw((string)($p['to'] ?? ''), (string)($p['to_name'] ?? ''),
            (string)($p['subject'] ?? ''), (string)($p['html'] ?? ''), (string)($p['text'] ?? '')));
    }
}
