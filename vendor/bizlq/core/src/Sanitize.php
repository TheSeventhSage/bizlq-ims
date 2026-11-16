<?php

namespace Bizlq\Core;

use DateTime;
/**
 * Sanitize - input cleaning. Output escaping is separate and always applied with e().
 */
class Sanitize
{
    public static function string(mixed $v, int $maxLen = 1000): string
    {
        if (is_array($v)) return '';
        $s = trim(strip_tags((string)$v));
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? '';
        return mb_substr($s, 0, $maxLen);
    }

    /** Multi-line text (notes, templates): keeps newlines, strips tags and control chars. */
    public static function text(mixed $v, int $maxLen = 2000): string
    {
        if (is_array($v)) return '';
        $s = trim(strip_tags((string)$v));
        $s = str_replace("\r\n", "\n", $s);
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? '';
        return mb_substr($s, 0, $maxLen);
    }

    public static function int(mixed $v): int
    {
        return (int)$v;
    }

    public static function date(mixed $v): ?string
    {
        if (!is_string($v)) return null;
        $d = DateTime::createFromFormat('Y-m-d', $v);
        if ($d && $d->format('Y-m-d') === (string)$v) {
            return (string)$v;
        }
        return null;
    }

    public static function email(mixed $v): ?string
    {
        $s = self::string($v, 190);
        if ($s === '') return null;
        return filter_var($s, FILTER_VALIDATE_EMAIL) ? $s : null;
    }
}
