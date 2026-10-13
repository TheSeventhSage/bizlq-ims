<?php
declare(strict_types=1);

namespace Ims\Modules\Tax;

use Bizlq\Core\Money;

// Prices a basket exactly: line discount, order discount, then VAT.
final class Pricing
{
    /** @param list<array{unit_price:int, qty:float|int|string, discount?:int, rate?:float|int|string}> $lines */
    public static function price(array $lines, int $orderDiscount = 0, bool $inclusive = false): array
    {
        $lines = array_values($lines);
        $after = [];
        $out = [];
        foreach ($lines as $i => $l) {
            if ((int)$l['unit_price'] < 0 || (float)$l['qty'] < 0) throw new \InvalidArgumentException('A price or quantity cannot be negative.');
            $list = Money::mulQty((int)$l['unit_price'], $l['qty']);
            $disc = min(max((int)($l['discount'] ?? 0), 0), max($list, 0));
            $out[$i] = ['list_total' => $list, 'discount' => $disc];
            $after[$i] = $list - $disc;
        }
        // Order discount shared by largest remainder, so none negative (F-049).
        $orderDiscount = min(max($orderDiscount, 0), array_sum($after));
        $shares = Money::split($orderDiscount, $after);
        $totals = ['net' => 0, 'tax' => 0, 'gross' => 0, 'discount' => 0];
        foreach ($out as $i => $row) {
            $amount = $after[$i] - $shares[$i];
            $rate = (int)round((float)($lines[$i]['rate'] ?? 0) * 100);
            if ($inclusive) {
                // The customer pays the shelf amount; VAT is inside it.
                $gross = $amount;
                $tax = $rate > 0 ? Money::ratio($gross, $rate, 10000 + $rate) : 0;
                $net = $gross - $tax;
            } else {
                $net = $amount;
                $tax = $rate > 0 ? Money::pct($net, $rate / 100) : 0;
                $gross = $net + $tax;
            }
            $out[$i] = ['list_total' => $row['list_total'], 'discount' => $row['discount'] + $shares[$i], 'net' => $net, 'tax' => $tax, 'gross' => $gross];
            $totals['net'] += $net; $totals['tax'] += $tax; $totals['gross'] += $gross; $totals['discount'] += $out[$i]['discount'];
        }
        return ['lines' => $out] + $totals;
    }
}
