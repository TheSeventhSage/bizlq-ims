<?php
// Bridge: the routed request's Context, read by old helpers.
final class CurrentContext
{
    private static ?\Bizlq\Core\Kernel\Context $ctx = null;

    public static function set(?\Bizlq\Core\Kernel\Context $ctx): void { self::$ctx = $ctx; }

    public static function get(): ?\Bizlq\Core\Kernel\Context { return self::$ctx; }

    // The acting user: routed Context first, then the session.
    public static function actorId(): ?int
    {
        if (self::$ctx !== null) return self::$ctx->userId;
        return !empty($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
    }
}
