<?php
/** Customers - customer master + receivables (FR-CUST-01/03/04). Enterprise; 'customers.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Customers are an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'payment') {
        $cid = (int)($_POST['customer_id'] ?? 0);
        [$ok, $res] = InvoiceModel::recordCustomerPayment(
            $cid,
            Sanitize::money($_POST['amount'] ?? 0),
            $_POST['method'] ?? 'cash',
            Sanitize::string($_POST['reference'] ?? '', 120),
            Sanitize::string($_POST['note'] ?? '', 255),
            Sanitize::date($_POST['paid_on'] ?? '') ?: null
        );
        $ok ? Flash::success('Payment recorded.') : Flash::error($res);
        redirect('customers.php?action=view&id=' . $cid);
    }

    $data = [
        'name'         => Sanitize::string($_POST['name'] ?? '', 160),
        'email'        => Sanitize::string($_POST['email'] ?? '', 200),
        'phone'        => Sanitize::string($_POST['phone'] ?? '', 60),
        'address'      => Sanitize::string($_POST['address'] ?? '', 400),
        'credit_limit' => Sanitize::money($_POST['credit_limit'] ?? 0),
        'notes'        => Sanitize::string($_POST['notes'] ?? '', 500),
        'is_active'    => isset($_POST['is_active']) ? 1 : 0,
    ];
    if ($action === 'create')     { [$ok, $e] = CustomerModel::create($data); }
    elseif ($action === 'update') { [$ok, $e] = CustomerModel::update((int)$_POST['id'], $data); }
    elseif ($action === 'delete') { [$ok, $e] = CustomerModel::delete((int)$_POST['id']); }
    elseif ($action === 'erase')  { [$ok, $e] = CustomerModel::erase((int)$_POST['id']); }
    else { $ok = false; $e = 'Unknown action.'; }
    $ok ? Flash::success('Saved.') : Flash::error($e);
    redirect('customers.php');
}

// ── Detail view ───────────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'view' && isset($_GET['id'])) {
    $customer = CustomerModel::find((int)$_GET['id']);
    if (!$customer) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }
    $balance  = CustomerModel::balance((int)$customer['id']);
    $invoices = InvoiceModel::forCustomer((int)$customer['id']);
    $hasOpen  = (bool)array_filter($invoices, fn($i) => in_array($i['status'], ['unpaid', 'partial'], true));

    ob_start();
    require FRONTEND_PATH . '/pages/customers/view.php';
    renderView('', ['pageTitle' => $customer['name'], 'content' => ob_get_clean()]);
    exit;
}

// ── List ──────────────────────────────────────────────────────────────────────
$customers = CustomerModel::all();
ob_start();
require FRONTEND_PATH . '/pages/customers/list.php';
renderView('', ['pageTitle' => 'Customers', 'content' => ob_get_clean()]);
