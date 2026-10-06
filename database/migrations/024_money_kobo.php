<?php
/**
 * 024 - money as integer kobo (NFR-MAINT-03, ROADMAP Phase 0.2).
 *
 * Converts every money column from DECIMAL(12,2) naira to BIGINT kobo, NON-DESTRUCTIVELY. For
 * each column `c`:
 *   1. add `c__k BIGINT` next to it and fill it with ROUND(c * 100) (exact decimal arithmetic in
 *      the database, no floats),
 *   2. verify: row count and SUM(c__k) must equal SUM(ROUND(c * 100)), and no row may differ,
 *   3. only then rename the original to `c_legacy_naira` (made nullable so new inserts need not
 *      supply it) and move `c__k` into the name `c`.
 * The old naira values therefore stay in the table, untouched, until a later migration removes
 * them once the owner has signed off the verification. Rolling back means renaming each
 * `c_legacy_naira` back to `c` (restoring the DECIMAL definition), or restoring the backup.
 *
 * Idempotent: a column that is already BIGINT is skipped, and a leftover `c__k` from an
 * interrupted run is rebuilt. A verification mismatch throws before any rename for that column.
 *
 * If the database holds any non-zero money value this migration refuses to run without
 * --confirm-backup (php database/migrate.php --confirm-backup), so a backup is a conscious step. Cross-check for
 * all tenants with database/tools/money_totals.php before and after.
 *
 * Runs under database/migrate.php with $pdo and $argv in scope.
 */

/** table => [column => default (null = no default)]. Quantities, factors and tax rates are not money. */
$money = [
    'batches'           => ['unit_cost' => 0],
    'cash_ups'          => ['expected_cash' => 0, 'counted_cash' => 0, 'variance' => 0],
    'cost_lots'         => ['unit_cost' => null],
    'credit_notes'      => ['amount' => null, 'applied_amount' => 0],
    'customer_payments' => ['amount' => null],
    'customers'         => ['credit_limit' => 0],
    'expenses'          => ['amount' => null],
    'financial_ledger'  => ['amount' => null],
    'grn_lines'         => ['unit_cost' => null],
    'invoices'          => ['total' => 0, 'amount_paid' => 0],
    'payments'          => ['amount' => null],
    'po_lines'          => ['unit_cost' => null],
    'products'          => ['cost_price' => null, 'selling_price' => null],
    'purchase_orders'   => ['subtotal' => 0],
    'return_lines'      => ['unit_price' => null, 'unit_cost' => null, 'line_net' => 0, 'tax_amount' => 0, 'line_cogs' => 0],
    'returns'           => ['refund_net' => 0, 'refund_tax' => 0, 'refund_gross' => 0, 'cogs_restored' => 0],
    'sale_cost_lots'    => ['unit_cost' => null],
    'sale_items'        => ['unit_price' => null, 'discount_amount' => 0, 'tax_amount' => 0, 'unit_cost' => null,
                            'line_revenue' => null, 'line_cogs' => null, 'line_gross_profit' => null],
    'sales'             => ['revenue' => 0, 'discount_total' => 0, 'tax_total' => 0, 'gross_total' => 0,
                            'cogs' => 0, 'gross_profit' => 0],
    'tenants'           => ['cash_variance_threshold' => 0],
];

$colType = static function (string $table, string $col) use ($pdo): ?string {
    $st = $pdo->prepare('SELECT data_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?');
    $st->execute([$table, $col]);
    $t = $st->fetchColumn();
    return $t === false ? null : strtolower((string)$t);
};

// Guard: a database that holds real money values needs a conscious backup step. A fresh install
// (or CI) has only zero-valued rows such as the seeded tenant, so it passes straight through.
$atStake = 0;
foreach ($money as $t => $cols) {
    foreach ($cols as $c => $_) {
        if ($colType($t, $c) !== 'decimal') continue;
        $atStake += (int)$pdo->query("SELECT COUNT(*) FROM `{$t}` WHERE `{$c}` <> 0")->fetchColumn();
    }
}
if ($atStake > 0 && !in_array('--confirm-backup', $argv, true)) {
    throw new RuntimeException(
        "024 converts money columns in place ({$atStake} non-zero money values found). "
        . 'Take a database backup (docs/BACKUP-DR.md), run database/tools/money_totals.php --out=before.json, '
        . 'then re-run: php database/migrate.php --confirm-backup'
    );
}

$converted = 0;
foreach ($money as $table => $cols) {
    foreach ($cols as $col => $default) {
        $type = $colType($table, $col);
        if ($type === null) throw new RuntimeException("Expected column {$table}.{$col} is missing.");
        if ($type !== 'decimal') continue; // already kobo

        $tmp    = "{$col}__k";
        $legacy = "{$col}_legacy_naira";
        if ($colType($table, $tmp) !== null) $pdo->exec("ALTER TABLE `{$table}` DROP COLUMN `{$tmp}`"); // scratch column of an interrupted run
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$tmp}` BIGINT NOT NULL DEFAULT 0 AFTER `{$col}`");
        $pdo->exec("UPDATE `{$table}` SET `{$tmp}` = ROUND(`{$col}` * 100)");

        $chk = $pdo->query(
            "SELECT COUNT(*) AS n, COALESCE(SUM(ROUND(`{$col}` * 100)),0) AS expect_sum,
                    COALESCE(SUM(`{$tmp}`),0) AS got_sum,
                    COALESCE(SUM(`{$tmp}` <> ROUND(`{$col}` * 100)),0) AS bad
               FROM `{$table}`"
        )->fetch(PDO::FETCH_ASSOC);
        if ((string)$chk['expect_sum'] !== (string)$chk['got_sum'] || (int)$chk['bad'] !== 0) {
            throw new RuntimeException("Kobo conversion mismatch on {$table}.{$col}: expected sum {$chk['expect_sum']}, got {$chk['got_sum']}, {$chk['bad']} bad rows. Column left unchanged.");
        }

        $def = $default === null ? 'BIGINT NOT NULL' : 'BIGINT NOT NULL DEFAULT ' . (int)$default;
        $pdo->exec("ALTER TABLE `{$table}` CHANGE COLUMN `{$col}` `{$legacy}` DECIMAL(12,2) NULL DEFAULT NULL");
        $pdo->exec("ALTER TABLE `{$table}` CHANGE COLUMN `{$tmp}` `{$col}` {$def}");
        $converted++;
    }
}
fwrite(STDOUT, "({$converted} columns converted) ");
