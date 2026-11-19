<?php
/** Suppliers - supplier master (FR-PUR-01). Enterprise-tier; requires 'purchasing.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Suppliers are an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';
    $data = [
        'name' => Sanitize::string($_POST['name'] ?? '', 160),
        'contact_name' => Sanitize::string($_POST['contact_name'] ?? '', 120),
        'email' => Sanitize::string($_POST['email'] ?? '', 200),
        'phone' => Sanitize::string($_POST['phone'] ?? '', 60),
        'terms' => Sanitize::string($_POST['terms'] ?? '', 200),
        'is_active' => isset($_POST['is_active']) ? 1 : 0,
    ];
    if ($action === 'create')      { [$ok,$e] = SupplierModel::create($data); }
    elseif ($action === 'update')  { [$ok,$e] = SupplierModel::update((int)$_POST['id'], $data); }
    elseif ($action === 'delete')  { [$ok,$e] = SupplierModel::delete((int)$_POST['id']); }
    else { $ok = false; $e = 'Unknown action.'; }
    $ok ? Flash::success('Saved.') : Flash::error($e);
    redirect('suppliers.php');
}

$suppliers = SupplierModel::all();
ob_start();
require FRONTEND_PATH . '/pages/buying/suppliers.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Suppliers', 'content' => $content]);
