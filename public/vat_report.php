<?php
/** VAT report (FR-TAX-05). Enterprise; requires 'financials.view'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) {
  Flash::error('Tax reporting is an Enterprise feature.');
  redirect('index.php');
}

$from = Sanitize::date($_GET['from'] ?? '') ?: date('Y-m-01');
$to = Sanitize::date($_GET['to'] ?? '') ?: date('Y-m-d');
$rep = TaxModel::vatReport($from, $to);

ob_start();
require FRONTEND_PATH . '/pages/money/vat_report.php';
renderView('', ['pageTitle' => 'VAT report', 'content' => ob_get_clean()]);
