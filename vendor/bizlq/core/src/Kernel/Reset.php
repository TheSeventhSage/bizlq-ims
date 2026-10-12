<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Per-request caches register here; cleared when a new Context starts.
final class Reset
{
    /** @var array<string,callable> */
    private static array $hooks = [];

    public static function register(string $name, callable $fn): void { self::$hooks[$name] = $fn; }

    public static function run(): void { foreach (self::$hooks as $fn) $fn(); }
}
