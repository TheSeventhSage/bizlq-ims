<?php
// 035a: fill reference_type, created_by and balance_after on existing ledger rows (safe to re-run).
$types = ['sale' => 'sale', 'void' => 'sale', 'purchase' => 'grn', 'return' => 'return', 'transfer' => 'transfer'];
$ref = $pdo->prepare('UPDATE stock_movements SET reference_type = ? WHERE movement_type = ? AND reference_id IS NOT NULL AND reference_type IS NULL');
foreach ($types as $movement => $refType) $ref->execute([$refType, $movement]);

$pdo->exec("UPDATE stock_movements sm JOIN sales s ON s.id = sm.reference_id AND s.tenant_id = sm.tenant_id
            SET sm.created_by = s.created_by WHERE sm.movement_type = 'sale' AND sm.created_by IS NULL");

// Balances are anchored on today's real on-hand and walked backwards, so the newest row is always right.
$set = $pdo->prepare('UPDATE stock_movements SET balance_after = ? WHERE id = ?');
$n = 0;
$products = $pdo->query('SELECT DISTINCT product_id FROM stock_movements WHERE balance_after IS NULL')->fetchAll(PDO::FETCH_COLUMN);
$onHand = $pdo->prepare('SELECT quantity FROM inventory WHERE product_id = ?');
$rowsOf = $pdo->prepare('SELECT id, quantity, balance_after FROM stock_movements WHERE product_id = ? ORDER BY id DESC');
foreach ($products as $pid) {
    $onHand->execute([$pid]);
    $bal = (float)($onHand->fetchColumn() ?: 0);
    $rowsOf->execute([$pid]);
    foreach ($rowsOf->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['balance_after'] !== null) { $bal = (float)$r['balance_after'] - (float)$r['quantity']; continue; }
        $set->execute([round($bal, 2), $r['id']]);
        $bal -= (float)$r['quantity'];
        $n++;
    }
}
fwrite(STDOUT, "({$n} ledger row(s) given a balance) ");
