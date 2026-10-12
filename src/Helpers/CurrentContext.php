<?php
// Bridge: the routed request's Context, read by old helpers.
final class CurrentContext
{
    private static ?\Bizlq\Core\Kernel\Context $ctx = null;

    public static function set(?\Bizlq\Core\Kernel\Context $ctx): void { self::$ctx = $ctx; }

    public static function get(): ?\Bizlq\Core\Kernel\Context { return self::$ctx; }
}
