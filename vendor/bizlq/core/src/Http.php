<?php

namespace Bizlq\Core;

/**
 * Http - response helpers, security headers and the hardened session cookie.
 */
class Http
{
    /** The strictest policy: same-origin scripts and styles only, no inline anything, no eval. */
    public const STRICT_CSP = "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'self'";

    /**
     * Security headers on every response. Pass an app-specific policy if it needs one (the IMS allows nonced
     * inline scripts and inline style attributes); the default is STRICT_CSP.
     */
    public static function securityHeaders(?string $csp = null): void
    {
        if (PHP_SAPI === 'cli' || headers_sent()) return;

        if (defined('APP_ENV') && APP_ENV === 'production') {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                     || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            if (!$isHttps) {
                header('Location: https://' . ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
                exit;
            }
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
        }

        header('X-Frame-Options: DENY');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Content-Security-Policy: ' . ($csp ?? self::STRICT_CSP));
    }

    public static function startSession(string $name): void
    {
        if (session_status() !== PHP_SESSION_NONE) return;
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),
        ]);
        session_name($name);
        session_start();
    }

    public static function json(array $data, int $code = 200): never
    {
        http_response_code($code);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
}
