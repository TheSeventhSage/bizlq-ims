<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// CSV Export
if (isset($_GET['export'])) {
    $from = Sanitize::date($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
    $to   = Sanitize::date($_GET['to']   ?? date('Y-m-d'))  ?? date('Y-m-d');
    $csv  = FinancialModel::exportCsv($from, $to);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="pnl_' . $from . '_' . $to . '.csv"');
    echo $csv;
    exit;
}

$from    = Sanitize::date($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
$to      = Sanitize::date($_GET['to']   ?? date('Y-m-d'))  ?? date('Y-m-d');
$pnl     = FinancialModel::pnl($from, $to);
$dailyDate = Sanitize::date($_GET['daily'] ?? date('Y-m-d')) ?? date('Y-m-d');
$daily   = FinancialModel::dailySummary($dailyDate);
$canSales = Permission::can('sales.record') || Permission::can('sales.view_all');

ob_start();
require FRONTEND_PATH . '/pages/money/financial.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Profit and loss', 'content' => $content]);
