<?php
/**
 * Money totals snapshot: per tenant, the exact sum of every money column in integer kobo, plus
 * cross-table reconciliations recomputed from line data. Works on both the DECIMAL(12,2) naira
 * schema and the BIGINT kobo schema (it asks information_schema which one a column is), so the
 * file written before the kobo migration can be diffed against the one written after.
 *
 *   php database/tools/money_totals.php --out=before.json
 *   php database/tools/money_totals.php --out=after.json
 *   php database/tools/money_totals.php --compare=before.json,after.json
 *
 * Exit code 1 if any figure differs. Read-only.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit('CLI only'); }
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';

/** Every money column (stored value is naira DECIMAL before the migration, kobo BIGINT after). */
const MONEY_COLUMNS = [
    'batches' => ['unit_cost'],
    'cash_movements' => ['amount'],
    'cash_ups' => ['expected_cash', 'counted_cash', 'variance'],
    'cost_lots' => ['unit_cost'],
    'credit_notes' => ['amount', 'applied_amount'],
    'customer_payments' => ['amount'],
    'customers' => ['credit_limit'],
    'expenses' => ['amount', 'input_tax'],
    'financial_ledger' => ['amount'],
    'grn_lines' => ['unit_cost'],
    'invoices' => ['total', 'amount_paid'],
    'po_lines' => ['unit_cost'],
    'products' => ['cost_price', 'selling_price'],
    'purchase_orders' => ['subtotal'],
    'return_lines' => ['unit_price', 'unit_cost', 'line_net', 'tax_amount', 'line_cogs'],
    'returns' => ['refund_net', 'refund_tax', 'refund_gross', 'cogs_restored'],
    'sale_cost_lots' => ['unit_cost'],
    'sale_items' => ['unit_price', 'discount_amount', 'tax_amount', 'unit_cost', 'line_revenue', 'line_cogs', 'line_gross_profit'],
    'sales' => ['revenue', 'discount_total', 'tax_total', 'gross_total', 'cogs', 'gross_profit'],
];
const TENANT_MONEY = ['tenants' => ['cash_variance_threshold']];

function colIsKobo(string $table, string $col): bool
{
    $t = Database::fetchValue(
        'SELECT data_type FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?',
        [$table, $col]
    );
    if ($t === false || $t === null) throw new RuntimeException("Missing column {$table}.{$col}");
    return $t !== 'decimal';
}

/** SQL expression giving a column in kobo, exact in both schemas. */
function koboExpr(string $table, string $col, string $alias = ''): string
{
    $c = ($alias !== '' ? "{$alias}." : '') . "`{$col}`";
    return colIsKobo($table, $col) ? $c : "ROUND({$c} * 100)";
}

if (isset($argv[1]) && str_starts_with($argv[1], '--compare=')) {
    [$a, $b] = explode(',', substr($argv[1], 10));
    $A = is_file($a) ? json_decode(file_get_contents($a), true) : null;
    $B = is_file($b) ? json_decode(file_get_contents($b), true) : null;
    if (!is_array($A) || !is_array($B)) { fwrite(STDERR, "Cannot read both files ({$a}, {$b}).
"); exit(2); }
    $diff = 0;
    foreach ($A as $tid => $figs) {
        foreach ($figs as $k => $v) {
            if (!isset($B[$tid][$k]) || (string)$B[$tid][$k] !== (string)$v) {
                $diff++;
                printf("DIFF tenant %s %s: before=%s after=%s\n", $tid, $k, $v, $B[$tid][$k] ?? 'MISSING');
            }
        }
    }
    printf("%d tenants, %d figures compared, %d differences\n", count($A), array_sum(array_map('count', $A)), $diff);
    exit($diff ? 1 : 0);
}

$out = null;
foreach ($argv as $a) if (str_starts_with($a, '--out=')) $out = substr($a, 6);
if ($out === null) { fwrite(STDERR, "Usage: --out=file.json | --compare=a.json,b.json\n"); exit(1); }

$tenants = array_column(Database::fetchAll('SELECT id FROM tenants ORDER BY id'), 'id');
$res = [];
foreach ($tenants as $tid) {
    $f = [];
    foreach (MONEY_COLUMNS as $table => $cols) {
        foreach ($cols as $col) {
            $e = koboExpr($table, $col);
            $f["{$table}.{$col}.sum"] = (string)Database::fetchValue("SELECT COALESCE(SUM({$e}),0) FROM `{$table}` WHERE tenant_id = ?", [$tid]);
        }
    }
    $e = koboExpr('tenants', 'cash_variance_threshold');
    $f['tenants.cash_variance_threshold'] = (string)Database::fetchValue("SELECT {$e} FROM tenants WHERE id = ?", [$tid]);

    // Reconciliations recomputed from the lines (the "recompute every stored total" check).
    $rev = koboExpr('sale_items', 'line_revenue', 'si');
    $f['recon.sales_revenue_minus_lines'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(" . koboExpr('sales', 'revenue', 's') . "),0) - COALESCE((SELECT SUM({$rev}) FROM sale_items si WHERE si.tenant_id = s.tenant_id),0)
           FROM sales s WHERE s.tenant_id = ? GROUP BY s.tenant_id", [$tid]) ?: '0';
    $f['recon.ledger_revenue_net'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(" . koboExpr('financial_ledger', 'amount') . "),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'revenue'", [$tid]);
    $f['recon.ledger_cogs_net'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(" . koboExpr('financial_ledger', 'amount') . "),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'cogs'", [$tid]);
    $f['recon.ledger_expense_net'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(" . koboExpr('financial_ledger', 'amount') . "),0) FROM financial_ledger WHERE tenant_id = ? AND type = 'expense'", [$tid]);
    $f['recon.receivables_open'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(" . koboExpr('invoices', 'total') . " - " . koboExpr('invoices', 'amount_paid') . "),0)
           FROM invoices WHERE tenant_id = ? AND status IN ('unpaid','partial')", [$tid]);
    $f['recon.invoice_paid_vs_payments'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(" . koboExpr('invoices', 'amount_paid') . "),0) - COALESCE((SELECT SUM(" . koboExpr('customer_payments', 'amount') . ") FROM customer_payments cp WHERE cp.tenant_id = ?),0)
           FROM invoices WHERE tenant_id = ?", [$tid, $tid]);
    $f['recon.stock_value_at_cost'] = (string)Database::fetchValue(
        "SELECT COALESCE(SUM(ROUND(i.quantity * " . koboExpr('products', 'cost_price', 'p') . ")),0)
           FROM inventory i JOIN products p ON p.id = i.product_id WHERE i.tenant_id = ?", [$tid]);
    $res[$tid] = $f;
}
file_put_contents($out, json_encode($res, JSON_PRETTY_PRINT));
printf("%d tenants, %d figures each -> %s\n", count($res), count(reset($res) ?: []), $out);
