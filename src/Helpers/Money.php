<?php
/**
 * Money - integer-kobo arithmetic (NFR-MAINT-03, ROADMAP Phase 0.2).
 *
 * Every stored and computed amount of money in the app is an int count of kobo (1 naira = 100
 * kobo). Floats never carry money: they are not exact (1.005 is really 1.00499999...), and
 * summing many of them drifts. The only places a decimal appears are the edges:
 *
 *   - a form field or CSV cell typed by a person        -> Money::parse()  (naira text in, kobo out)
 *   - a screen, receipt, export or e-mail shown to one  -> Money::format() / Money::input()
 *
 * Quantities and tax rates stay decimal (a quantity may be 2.5 kg, a rate 7.5 %), so the two
 * operations that multiply money by a decimal, mulQty() and pct(), do their arithmetic on scaled
 * integers and round exactly once, half away from zero. No bcmath dependency: shared hosts do
 * not always ship it, and 64-bit integer math is enough for any realistic amount (guarded).
 */
final class Money
{
    private const QTY_SCALE  = 10000; // quantities carry up to 4 decimal places
    private const RATE_SCALE = 100;   // tax rates carry up to 2 decimal places (7.50 %)

    /**
     * Naira text or number -> kobo. Accepts "1,234.56", "₦1234.5", 1234.5, "1234". Half-up at the
     * third decimal ("10.005" -> 1001). Garbage and empty input read as 0, like (float)"" did.
     */
    public static function parse(mixed $naira): int
    {
        if (is_int($naira)) return $naira * 100;
        if (is_float($naira)) $naira = sprintf('%.4F', $naira);
        // <input type="number"> may legally submit exponent notation ("1e3"); read it as a number.
        if (is_string($naira) && preg_match('/^\s*[-+]?(\d+\.?\d*|\.\d+)[eE][-+]?\d+\s*$/', $naira)) {
            $naira = sprintf('%.4F', (float)$naira);
        }
        $s = preg_replace('/[^0-9.\-]/', '', (string)$naira);
        if ($s === '' || $s === '-' || $s === '.') return 0;
        $neg = $s[0] === '-';
        $s   = ltrim($s, '-');
        [$whole, $frac] = array_pad(explode('.', $s, 2), 2, '');
        $whole = $whole === '' ? '0' : $whole;
        $frac  = str_pad(preg_replace('/\D/', '', $frac), 3, '0');
        $kobo  = (int)$whole * 100 + (int)substr($frac, 0, 2) + ((int)$frac[2] >= 5 ? 1 : 0);
        return $neg ? -$kobo : $kobo;
    }

    /** Kobo -> "1,234.56" (no symbol). */
    public static function format(int $kobo): string
    {
        return number_format((float)self::toNairaString($kobo), 2, '.', ',');
    }

    /** Kobo -> "1234.56" for an <input value> or a CSV cell: no separators, always two decimals. */
    public static function input(int $kobo): string
    {
        return self::toNairaString($kobo);
    }

    /** Kobo -> naira decimal string ("-1234.05") built from integers, never from a float. */
    private static function toNairaString(int $kobo): string
    {
        $neg = $kobo < 0;
        $abs = abs($kobo);
        $s   = intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
        return ($neg ? '-' : '') . $s;
    }

    /** kobo x quantity (decimal), rounded once, half away from zero. */
    public static function mulQty(int $kobo, float|int|string $qty): int
    {
        $q = (int)round((float)$qty * self::QTY_SCALE);
        return self::scaled($kobo, $q, self::QTY_SCALE);
    }

    /** kobo x percentage rate (7.5 means 7.5 %), rounded once, half away from zero. */
    public static function pct(int $kobo, float|int|string $ratePct): int
    {
        $r = (int)round((float)$ratePct * self::RATE_SCALE);
        return self::scaled($kobo, $r, self::RATE_SCALE * 100);
    }

    /** kobo x (num / den) for pro-rata shares (return of part of a line), rounded once. */
    public static function ratio(int $kobo, float|int|string $num, float|int|string $den): int
    {
        $n = (int)round((float)$num * self::QTY_SCALE);
        $d = (int)round((float)$den * self::QTY_SCALE);
        if ($d === 0) return 0;
        return self::scaled($kobo, $n, $d);
    }

    /** kobo / quantity -> kobo per unit, rounded once (e.g. a carton cost split into units). */
    public static function perUnit(int $kobo, float|int|string $qty): int
    {
        return self::ratio($kobo, 1, $qty);
    }

    /**
     * Split $total across $weights so the parts sum to $total exactly (largest remainder).
     * Used for an order-level discount spread over lines: nobody gains or loses a kobo.
     */
    public static function split(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        $n   = count($weights);
        if ($n === 0) return [];
        if ($sum <= 0 || $total === 0) return array_fill_keys(array_keys($weights), 0);
        $parts = []; $rem = [];
        $given = 0;
        foreach ($weights as $k => $w) {
            $exact    = $total * $w;                 // exact numerator over $sum
            $parts[$k] = intdiv($exact, $sum);
            $rem[$k]   = $exact % $sum;
            $given    += $parts[$k];
        }
        $left = $total - $given;                     // 0 <= $left < $n
        arsort($rem);
        foreach (array_keys($rem) as $k) {
            if ($left <= 0) break;
            $parts[$k]++;
            $left--;
        }
        return $parts;
    }

    /** (kobo * num) / den rounded half away from zero, with an overflow guard. */
    private static function scaled(int $kobo, int $num, int $den): int
    {
        if ($kobo === 0 || $num === 0) return 0;
        if (abs($kobo) > intdiv(PHP_INT_MAX >> 2, abs($num))) { // headroom for the x2 rounding step below
            throw new RuntimeException('Money amount too large to compute safely.');
        }
        $prod = $kobo * $num;
        $sign = $prod < 0 ? -1 : 1;
        return $sign * intdiv(abs($prod) * 2 + $den, 2 * $den);
    }
}
