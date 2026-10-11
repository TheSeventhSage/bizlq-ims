<?php
/**
 * Ledger-consistency probe (FR-RECON-08 monitor).
 *
 * Reports products whose on-hand balance diverges from the sum of their DELTA stock
 * movements. Under the append-only ledger, movements logged since the Phase-0.1 fix are
 * all deltas, so any NEW divergence indicates a bug. Historical 'opening'/'closing' rows
 * (pre-fix) stored absolute snapshots, so a tenant that traded before the fix will show a
 * constant, frozen offset - that is the known baseline, not a regression.
 *
 *   php database/tests/ledger_probe.php            # all tenants
 *   php database/tests/ledger_probe.php <tenantId> # one tenant
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/_test_bootstrap.php';

$tenantFilter = isset($argv[1]) ? (int)$argv[1] : null;
$params = [];
$where  = 'p.is_deleted = 0';
if ($tenantFilter !== null) { $where .= ' AND p.tenant_id = ?'; $params[] = $tenantFilter; }

$rows = Database::fetchAll(
    "SELECT p.tenant_id, p.id AS product_id, p.name,
            COALESCE(i.quantity,0) AS on_hand,
            COALESCE((SELECT SUM(sm.quantity) FROM stock_movements sm
                      WHERE sm.product_id=p.id AND sm.tenant_id=p.tenant_id),0) AS movement_sum
     FROM products p
     LEFT JOIN inventory i ON i.product_id=p.id AND i.tenant_id=p.tenant_id
     WHERE {$where}
     ORDER BY p.tenant_id, p.name",
    $params
);

$divergent = 0;
foreach ($rows as $r) {
    $diff = (float)$r['on_hand'] - (float)$r['movement_sum'];
    if (abs($diff) > 0.0001) {
        $divergent++;
        printf("  tenant %-3d  product %-4d  %-24s on_hand=%-10s Σmov=%-10s  diff=%s\n",
            $r['tenant_id'], $r['product_id'], substr($r['name'], 0, 24),
            $r['on_hand'], $r['movement_sum'], $diff);
    }
}
printf("\nChecked %d product(s); %d divergent.\n", count($rows), $divergent);
echo $divergent === 0
    ? "OK - every product's on-hand equals the sum of its movements.\n"
    : "NOTE - divergences above pre-date the Phase-0.1 fix (frozen baseline) unless they involve movements created after it.\n";

// Location invariant (FR-LOC): Main is the derived remainder, so the other locations together can never
// (and stock in transit) can never hold more than the product total. A negative Main means stock was
// moved or sold somewhere it was not.
$negMain = Database::fetchAll(
    "SELECT p.tenant_id, p.id AS product_id, p.name, i.quantity AS total,
            COALESCE((SELECT SUM(sbl.quantity) FROM stock_by_location sbl JOIN locations l ON l.id = sbl.location_id AND l.is_main = 0
                       WHERE sbl.product_id = p.id AND sbl.tenant_id = p.tenant_id), 0)
          + COALESCE((SELECT SUM(t.quantity) FROM stock_transfers t
                       WHERE t.product_id = p.id AND t.tenant_id = p.tenant_id AND t.status = 'in_transit'), 0) AS elsewhere
       FROM products p
       JOIN inventory i ON i.product_id = p.id AND i.tenant_id = p.tenant_id
      WHERE {$where}
     HAVING elsewhere > total + 0.0001",
    $params
);
foreach ($negMain as $r) {
    printf("  LOCATION tenant %-3d  product %-4d  %-24s total=%-10s held at other locations=%-10s  => Main is negative\n",
        $r['tenant_id'], $r['product_id'], substr($r['name'], 0, 24), $r['total'], $r['elsewhere']);
}
echo $negMain ? "\nFAIL - " . count($negMain) . " product(s) have a negative Main Location.\n" : "OK - no product has a negative Main Location.\n";
if ($negMain) exit(1);
