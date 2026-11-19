<?php
/** Invoices & receivables (FR-CUST-03/04/06). Enterprise; requires 'customers.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Invoicing is an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    if (($_POST['action'] ?? '') === 'payment') {
        $invId = (int)($_POST['invoice_id'] ?? 0);
        [$ok, $e] = InvoiceModel::recordPayment(
            $invId,
            Sanitize::money($_POST['amount'] ?? 0),
            $_POST['method'] ?? 'cash',
            Sanitize::string($_POST['reference'] ?? '', 120),
            Sanitize::string($_POST['note'] ?? '', 255),
            Sanitize::date($_POST['paid_on'] ?? '') ?: null
        );
        $ok ? Flash::success('Payment recorded.') : Flash::error($e);
        redirect('invoices.php?action=view&id=' . $invId);
    }
    redirect('invoices.php');
}

// ── Detail view ───────────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'view' && isset($_GET['id'])) {
    $inv = InvoiceModel::find((int)$_GET['id']);
    if (!$inv) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }
    $lines       = $inv['sale_id'] ? SaleModel::items((int)$inv['sale_id']) : [];
    $payments    = InvoiceModel::payments((int)$inv['id']);
    $outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
    $canPay      = in_array($inv['status'], ['unpaid', 'partial'], true);

    ob_start();
    require FRONTEND_PATH . '/pages/invoices/view.php';
    renderView('', ['pageTitle' => $inv['invoice_number'], 'content' => ob_get_clean()]);
    exit;
}

// ── Aged receivables report ───────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'aged') {
    $aged = CustomerModel::agedReceivables();
    ob_start();
    require FRONTEND_PATH . '/pages/invoices/aged.php';
    renderView('', ['pageTitle' => 'Aged Receivables', 'content' => ob_get_clean()]);
    exit;
}

// ── List ──────────────────────────────────────────────────────────────────────
$page    = max(1, (int)($_GET['page'] ?? 1));
$filters = ['status' => $_GET['status'] ?? '', 'open' => isset($_GET['open']) ? 1 : 0];
$result  = InvoiceModel::all($filters, $page);
$outTotal = InvoiceModel::totalOutstanding();
$baseUrl = BASE_URL . '/invoices.php?' . http_build_query(array_filter(['status' => $filters['status'], 'open' => $filters['open']]));

ob_start();
require FRONTEND_PATH . '/pages/invoices/list.php';
renderView('', ['pageTitle' => 'Invoices', 'content' => ob_get_clean()]);
