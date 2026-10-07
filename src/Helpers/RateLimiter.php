<?php
/**
 * RateLimiter - simple fixed-window throttle backed by the `rate_limits` table.
 *
 * Complements (does not replace) the per-account login lockout in Auth: this throttles
 * by IP so an attacker can't spread attempts across many accounts, and protects the
 * registration and webhook endpoints from abuse. No external cache required.
 */
class RateLimiter
{
    /**
     * Record one hit against $key and return true if still within the allowed $max
     * per $windowSecs, false if the limit is exceeded.
     */
    public static function check(string $key, int $max, int $windowSecs): bool
    {
        $key = substr($key, 0, 191);
        $row = Database::fetchOne(
            'SELECT attempts, window_start FROM rate_limits WHERE bucket = ?',
            [$key]
        );

        // No row yet, or the previous window has elapsed → start a fresh window.
        if (!$row || strtotime($row['window_start']) < time() - $windowSecs) {
            Database::query(
                'INSERT INTO rate_limits (bucket, attempts, window_start) VALUES (?, 1, NOW())
                 ON DUPLICATE KEY UPDATE attempts = 1, window_start = NOW()',
                [$key]
            );
            return true;
        }

        if ((int)$row['attempts'] >= $max) {
            return false;
        }

        Database::query('UPDATE rate_limits SET attempts = attempts + 1 WHERE bucket = ?', [$key]);
        return true;
    }

    /** Has $key already used up $max hits in the current window? Reads only; records nothing. */
    public static function exceeded(string $key, int $max, int $windowSecs): bool
    {
        $row = Database::fetchOne('SELECT attempts, window_start FROM rate_limits WHERE bucket = ?', [substr($key, 0, 191)]);
        return $row && strtotime($row['window_start']) >= time() - $windowSecs && (int)$row['attempts'] >= $max;
    }

    /** Best-effort client IP (REMOTE_ADDR; behind a trusted proxy, wire in X-Forwarded-For). */
    public static function clientIp(): string
    {
        return $_SERVER['REMOTE_ADDR'] ?? 'cli';
    }
}
