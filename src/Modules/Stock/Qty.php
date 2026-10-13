<?php
declare(strict_types=1);

namespace Ims\Modules\Stock;

// Stock quantities as integers of ten-thousandths, never floats.
final class Qty
{
    public const SCALE = 10000;

    public static function of(float|int|string|null $q): int
    {
        return (int)round((float)$q * self::SCALE);
    }

    public static function str(int $scaled): string
    {
        $sign = $scaled < 0 ? '-' : '';
        $a = abs($scaled);
        return $sign . intdiv($a, self::SCALE) . '.' . str_pad((string)($a % self::SCALE), 4, '0', STR_PAD_LEFT);
    }

    public static function float(int $scaled): float
    {
        return (float)self::str($scaled);
    }
}
