<?php

namespace Bizlq\Core;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;
/**
 * Time - Africa/Lagos helpers. The database stores DATETIME values in Lagos local time
 * (the IMS does the same); the wire uses ISO 8601 with offset.
 */
class Time
{
    public static function tz(): DateTimeZone
    {
        static $tz = null;
        return $tz ??= new DateTimeZone('Africa/Lagos');
    }

    public static function now(): string
    {
        return (new DateTimeImmutable('now', self::tz()))->format('Y-m-d H:i:s');
    }

    public static function today(): string
    {
        return (new DateTimeImmutable('now', self::tz()))->format('Y-m-d');
    }

    /** ISO 8601 (any offset) to Lagos "Y-m-d H:i:s". Null if unparseable. */
    public static function fromIso(mixed $iso): ?string
    {
        if (!is_string($iso) || trim($iso) === '') return null;
        try {
            return (new DateTimeImmutable($iso))->setTimezone(self::tz())->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Lagos "Y-m-d H:i:s" to ISO 8601 with offset. */
    public static function toIso(?string $dt): ?string
    {
        if ($dt === null || $dt === '') return null;
        return (new DateTimeImmutable($dt, self::tz()))->format('c');
    }

    /** First day of the month containing $ref (default today), as Y-m-d. */
    public static function monthStart(?string $ref = null): string
    {
        return (new DateTimeImmutable($ref ?? 'now', self::tz()))->format('Y-m-01');
    }

    public static function daysAgo(int $days): string
    {
        return (new DateTimeImmutable('now', self::tz()))->modify("-{$days} days")->format('Y-m-d H:i:s');
    }

    /** First day of the month, $months months back. */
    public static function monthsAgoStart(int $months): string
    {
        return (new DateTimeImmutable('first day of this month', self::tz()))->modify("-{$months} months")->format('Y-m-d');
    }

    /** "6 Oct 2026" */
    public static function date(?string $dt): string
    {
        if (!$dt) return '';
        return (new DateTimeImmutable($dt, self::tz()))->format('j M Y');
    }

    /** "6 Oct 2026, 2:05 pm" */
    public static function dateTime(?string $dt): string
    {
        if (!$dt) return '';
        return (new DateTimeImmutable($dt, self::tz()))->format('j M Y, g:i a');
    }

    /** Minute-level phrase for recent events: "just now", "5 minutes ago", "3 hours ago"; older falls back to ago(). */
    public static function minutesAgo(?string $dt, ?int $now = null): string
    {
        if (!$dt) return 'never';
        $secs = ($now ?? time()) - (new DateTimeImmutable($dt, self::tz()))->getTimestamp();
        if ($secs < 90)    return 'just now';
        if ($secs < 3600)  return intdiv($secs, 60) . ' minutes ago';
        if ($secs < 86400) { $h = intdiv($secs, 3600); return $h . ($h === 1 ? ' hour ago' : ' hours ago'); }
        return self::ago($dt);
    }

    /** Friendly relative phrase: "today", "3 days ago", "2 months ago". */
    public static function ago(?string $dt): string
    {
        if (!$dt) return 'never';
        $then = new DateTimeImmutable($dt, self::tz());
        $now  = new DateTimeImmutable('now', self::tz());
        $days = (int)$then->setTime(0, 0)->diff($now->setTime(0, 0))->format('%r%a');
        if ($days <= 0)  return 'today';
        if ($days === 1) return 'yesterday';
        if ($days < 30)  return $days . ' days ago';
        if ($days < 365) { $m = max(1, intdiv($days, 30)); return $m . ($m === 1 ? ' month ago' : ' months ago'); }
        $y = intdiv($days, 365);
        return $y . ($y === 1 ? ' year ago' : ' years ago');
    }
}
