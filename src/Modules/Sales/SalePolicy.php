<?php
declare(strict_types=1);

namespace Ims\Modules\Sales;

use RuntimeException;

// Who may discount, change a price or sell below cost.
final class SalePolicy
{
    // Returns the audit actions to record for allowed overrides.
    public static function check(array $lines, int $orderDiscount, int $afterLine): array
    {
        if (\CurrentContext::actorId() === null) return [];
        $audits = [];
        $can = fn(string $k) => \Permission::can($k);
        $limit = function (string $k): ?float { $l = \Permission::limit($k); return isset($l['max_pct']) ? (float)$l['max_pct'] : null; };
        foreach ($lines as $l) {
            if ($l['net'] <= 0 && !$l['free']) throw new RuntimeException("{$l['name']}: a free item must be marked as free.");
            $totalCut = max(0.0, -$l['price_changed_pct']) + ($l['list_total'] > 0 ? $l['line_discount'] * 100 / $l['list_total'] : 0.0);
            $capDisc = $limit('sales.discount'); $capPrice = $limit('sales.price_override');
            if ($l['line_discount'] > 0 && $l['price_changed_pct'] < 0 && ($cap = max($capDisc ?? 0.0, $capPrice ?? 0.0)) > 0 && $totalCut > $cap + 0.0001) {
                throw new RuntimeException("{$l['name']}: price and discount together are over your limit of {$cap}%.");
            }
            if ($l['list_total'] > 0 && $l['line_discount'] > 0) {
                if (!$can('sales.discount')) throw new RuntimeException('You may not give discounts.');
                $pct = $l['line_discount'] * 100 / $l['list_total'];
                if (($max = $limit('sales.discount')) !== null && $pct > $max + 0.0001) throw new RuntimeException("{$l['name']}: a discount of " . round($pct, 1) . "% is over your limit of {$max}%.");
            }
            if ($l['price_changed_pct'] != 0.0) {
                if (!$can('sales.price_override')) throw new RuntimeException("{$l['name']}: you may not change the selling price.");
                if ($l['price_changed_pct'] < 0 && ($max = $limit('sales.price_override')) !== null && -$l['price_changed_pct'] > $max + 0.0001) {
                    throw new RuntimeException("{$l['name']}: a price " . round(-$l['price_changed_pct'], 1) . "% below list is over your limit of {$max}%.");
                }
                $audits[] = 'sale.price_override';
            }
            if ($l['net'] < $l['cost'] && !($l['net'] <= 0 && $l['free'])) {
                if (!$can('sales.below_cost')) throw new RuntimeException("{$l['name']}: selling below cost needs permission.");
                $audits[] = 'sale.below_cost_override';
            }
        }
        if ($orderDiscount > 0) {
            if (!$can('sales.discount')) throw new RuntimeException('You may not give discounts.');
            $pct = $afterLine > 0 ? $orderDiscount * 100 / $afterLine : 0;
            if (($max = $limit('sales.discount')) !== null && $pct > $max + 0.0001) throw new RuntimeException('An order discount of ' . round($pct, 1) . "% is over your limit of {$max}%.");
        }
        return array_values(array_unique($audits));
    }
}
