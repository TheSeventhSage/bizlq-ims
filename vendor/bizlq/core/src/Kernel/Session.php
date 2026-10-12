<?php
declare(strict_types=1);

namespace Bizlq\Core\Kernel;

// Hardened PHP session: strict mode, idle timeout, login rotation.
final class Session
{
    public const ACTIVITY_KEY = 'last_activity';
    public const RETURN_KEY = 'return_to';

    private bool $expired = false;

    public function __construct(private string $name, private int $idleSeconds = 3600, private ?Clock $clock = null) {}

    public function start(bool $secure): void
    {
        if (PHP_SAPI === 'cli') {
            // In-process tests use the plain array, no cookie.
            if (!isset($_SESSION) || !is_array($_SESSION)) $_SESSION = [];
        } elseif (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');
            session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $secure]);
            session_name($this->name);
            session_start();
        }
        $last = $_SESSION[self::ACTIVITY_KEY] ?? null;
        if (is_int($last) && $this->now() - $last > $this->idleSeconds) {
            $this->destroy();
            $this->expired = true;
            if (PHP_SAPI !== 'cli') session_start();
        }
    }

    public function expired(): bool { return $this->expired; }

    // Call only for signed-in users, as today.
    public function touch(): void { $_SESSION[self::ACTIVITY_KEY] = $this->now(); }

    // New id and a new CSRF token after sign-in.
    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE && PHP_SAPI !== 'cli') session_regenerate_id(true);
        unset($_SESSION['csrf_token']);
    }

    public function destroy(): void
    {
        $_SESSION = [];
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'httponly' => true, 'samesite' => 'Lax', 'secure' => $p['secure']]);
            session_destroy();
        }
    }

    public function close(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    }

    public function get(string $key, mixed $default = null): mixed { return $_SESSION[$key] ?? $default; }

    public function set(string $key, mixed $value): void { $_SESSION[$key] = $value; }

    public function forget(string $key): void { unset($_SESSION[$key]); }

    public function pull(string $key, mixed $default = null): mixed
    {
        $v = $_SESSION[$key] ?? $default;
        unset($_SESSION[$key]);
        return $v;
    }

    // Local paths only: no scheme, no protocol-relative, no backslash or newline.
    public static function safeReturn(string $path): ?string
    {
        // Browsers strip tabs and newlines, so any control byte could hide '//'.
        if ($path === '' || $path[0] !== '/' || str_starts_with($path, '//') || strpbrk($path, '\\') !== false || preg_match('/[\x00-\x1F\x7F]/', $path)) return null;
        return $path;
    }

    public function rememberReturn(string $path): void
    {
        $safe = self::safeReturn($path);
        if ($safe !== null) $this->set(self::RETURN_KEY, $safe);
    }

    public function takeReturn(string $fallback): string
    {
        $v = $this->pull(self::RETURN_KEY);
        return is_string($v) && self::safeReturn($v) !== null ? $v : $fallback;
    }

    private function now(): int
    {
        return $this->clock ? $this->clock->now()->getTimestamp() : time();
    }
}
