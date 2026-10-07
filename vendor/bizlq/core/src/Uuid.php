<?php

namespace Bizlq\Core;

/**
 * Uuid - v4 (random) and v5 (name based, deterministic) generators.
 */
class Uuid
{
    /** Fixed namespace for deterministic backfill event ids. */
    public const NS_BIZLQ_BACKFILL = '6f0d1f6e-8b5c-4a39-9d6e-2f1b7c3a5e41';

    public static function v4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return self::format($b);
    }

    public static function v5(string $namespace, string $name): string
    {
        $ns = hex2bin(str_replace('-', '', $namespace));
        $b  = substr(sha1($ns . $name, true), 0, 16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x50);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return self::format($b);
    }

    public static function isValid(string $s): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $s) === 1;
    }

    private static function format(string $b): string
    {
        $h = bin2hex($b);
        return sprintf('%s-%s-%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 12, 4), substr($h, 16, 4), substr($h, 20, 12));
    }
}
