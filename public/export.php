<?php
/** Accounting exports (FR-ANALYTICS-04): P&L, VAT return, and ledger as CSV. Enterprise; 'financials.view'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Exports are an Enterprise feature.'); redirect('index.php'); }

$type = $_GET['type'] ?? '';
$from = Sanitize::date($_GET['from'] ?? '') ?: date('Y-m-01');
$to   = Sanitize::date($_GET['to'] ?? '') ?: date('Y-m-d');
$tid  = Tenant::id();

// If no (valid) type requested, show the little export console.
if (!in_array($type, ['pl', 'vat', 'ledger'], true)) {
    ob_start();
    require FRONTEND_PATH . '/pages/money/export.php';
    renderView('', ['pageTitle' => 'Exports', 'content' => ob_get_clean()]);
    exit;
}

// ── Stream the CSV ───────────────────────────────────────────────────────────────
if (class_exists('AuditModel')) AuditModel::log('export.' . $type, 'report', null, null, ['from' => $from, 'to' => $to], $tid);

$filename = "bizlq_{$type}_{$from}_to_{$to}.csv";
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
$out = fopen('php://output', 'w');
$w = fn(array $row) => csv_put($out, $row);

if ($type === 'pl') {
    $revenue = (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id=? AND type='revenue' AND ledger_date BETWEEN ? AND ?", [$tid, $from, $to]);
    $cogs    = (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id=? AND type='cogs' AND ledger_date BETWEEN ? AND ?", [$tid, $from, $to]);
    $expense = (int)Database::fetchValue("SELECT COALESCE(SUM(amount),0) FROM financial_ledger WHERE tenant_id=? AND type='expense' AND ledger_date BETWEEN ? AND ?", [$tid, $from, $to]);
    $gross   = $revenue - $cogs;
    $net     = $gross - $expense;
    $w(['Profit & Loss', "{$from} to {$to}"]);
    $w([]);
    $w(['Line', 'Amount']);
    $w(['Revenue (net of tax)', Money::input($revenue)]);
    $w(['Cost of goods sold', Money::input(-$cogs)]);
    $w(['Gross profit', Money::input($gross)]);
    $w(['Operating expenses', Money::input(-$expense)]);
    $w(['Net profit', Money::input($net)]);
    fclose($out); exit;
}

if ($type === 'vat') {
    $v = TaxModel::vatReport($from, $to, $tid);
    $w(['VAT Return', "{$from} to {$to}"]);
    $w([]);
    $w(['Line', 'Net', 'Tax']);
    $w(['Output tax (sales)', Money::input($v['sales_net'] ?? 0), Money::input($v['output_tax'] ?? 0)]);
    $w(['Less returns', Money::input(-($v['returns_net'] ?? 0)), Money::input(-($v['returns_tax'] ?? 0))]);
    $w(['Input tax (purchases)', Money::input($v['purchases_net'] ?? 0), Money::input($v['input_tax'] ?? 0)]);
    $w(['Net VAT payable', '', Money::input($v['net_payable'] ?? 0)]);
    fclose($out); exit;
}

// ledger (raw)
$w(['Date', 'Type', 'Amount', 'Reference', 'Description']);
$rows = Database::fetchAll(
    "SELECT ledger_date, type, amount, reference_type, reference_id, description
       FROM financial_ledger WHERE tenant_id=? AND ledger_date BETWEEN ? AND ?
       ORDER BY ledger_date, id",
    [$tid, $from, $to]
);
foreach ($rows as $r) {
    $w([$r['ledger_date'], $r['type'], Money::input((int)$r['amount']),
        trim(($r['reference_type'] ?? '') . ' ' . ($r['reference_id'] ?? '')), $r['description']]);
}
fclose($out); exit;
