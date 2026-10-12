<?php

namespace Bizlq\Core;

/**
 * Csrf - token generation and validation (session based). Also reachable as the global name CSRF.
 */
class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function field(): string
    {
        return '<input type="hidden" name="csrf_token" value="' . self::token() . '">';
    }

    public static function verify(): bool
    {
        $token = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
        return is_string($token) && $token !== '' && hash_equals(self::token(), $token);
    }

    public static function require(): void
    {
        if (!self::verify()) {
            http_response_code(403);
            die('Invalid request token. Go back, refresh the page and try again.');
        }
    }
}
