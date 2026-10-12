<?php
declare(strict_types=1);

namespace Bizlq\Core;

// CSV lines with formula-safe text cells; numbers stay numbers.
final class Csv
{
    public static function safeCell(string $v): string
    {
        return $v !== '' && strpos("=+-@\t\r", $v[0]) !== false ? "'" . $v : $v;
    }

    /** @param array<int,callable> $format column index => formatter run before the safety rule */
    public static function line(array $cells, array $format = []): string
    {
        $out = [];
        foreach (array_values($cells) as $i => $c) {
            if (isset($format[$i])) $c = ($format[$i])($c);
            if (is_int($c) || is_float($c) || (is_string($c) && preg_match('/^-?\d+(\.\d+)?$/', $c))) { $out[] = (string)$c; continue; }
            $s = self::safeCell((string)$c);
            $out[] = preg_match('/[",\r\n]/', $s) || $s !== trim($s) ? '"' . str_replace('"', '""', $s) . '"' : $s;
        }
        return implode(',', $out) . "\r\n";
    }
}
