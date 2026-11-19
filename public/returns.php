<?php
// Returns and refunds; small shops when later-day refunds are on.
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
$laterDay = (new Ims\Modules\Settings\SettingsService())->forBusiness(Tenant::id())->get('returns.later_day');
if (!Tier::isEnterprise() && !$laterDay && ReconPolicy::isManual()) { Flash::error('Refunds on a later day are switched off in Settings.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $saleId = (int)($_POST['sale_id'] ?? 0);
    $lines  = [];
    foreach ($_POST['lines'] ?? [] as $saleItemId => $l) {
        $qty = Sanitize::decimal($l['quantity'] ?? 0);
        if ($qty > 0) $lines[] = ['sale_item_id' => (int)$saleItemId, 'quantity' => $qty, 'write_off' => !empty($l['write_off'])];
    }
    $res = ReturnModel::create(
        $saleId, $lines,
        $_POST['refund_method'] ?? 'cash',
        Sanitize::string($_POST['reason'] ?? '', 255)
    );
    if ($res['success']) {
        $msg = "Return #{$res['return_id']} recorded.";
        if (!empty($res['credit_note_id'])) $msg .= ' Credit note issued against the customer balance.';
        Flash::success($msg);
        redirect('returns.php?action=view&id=' . $res['return_id']);
    }
    Flash::error($res['error']);
    redirect('returns.php' . ($saleId ? '?action=new&sale_id=' . $saleId : ''));
}

$action = $_GET['action'] ?? 'list';

// ── Detail ────────────────────────────────────────────────────────────────────
if ($action === 'view' && isset($_GET['id'])) {
    $ret = ReturnModel::find((int)$_GET['id']);
    if (!$ret) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }
    $lines = ReturnModel::lines((int)$ret['id']);
    ob_start();
    require FRONTEND_PATH . '/pages/returns/view.php';
    renderView('', ['pageTitle' => 'Return #' . $ret['id'], 'content' => ob_get_clean()]);
    exit;
}

// ── New return ────────────────────────────────────────────────────────────────
if ($action === 'new') {
    $saleId = (int)($_GET['sale_id'] ?? 0);
    $sale   = $saleId ? SaleModel::find($saleId) : null;

    if (!$sale) {
        // Step 1 - choose the sale being returned against.
        $recent = SaleModel::all(['status' => 'completed'], max(1, (int)(is_string($_GET['page'] ?? null) ? $_GET['page'] : 1)));
        ob_start();
        require FRONTEND_PATH . '/pages/returns/pick_sale.php';
        renderView('', ['pageTitle' => 'New Return', 'content' => ob_get_clean()]);
        exit;
    }

    // Step 2 - pick lines + quantities + refund method.
    $lines      = ReturnModel::returnableLines($saleId);
    $anyLeft    = (bool)array_filter($lines, fn($l) => $l['returnable_qty'] > 0.005);
    $hasCust    = !empty($sale['customer_id']);
    ob_start();
    require FRONTEND_PATH . '/pages/returns/form.php';
    renderView('', ['pageTitle' => 'New Return', 'content' => ob_get_clean()]);
    exit;
}

// ── List ──────────────────────────────────────────────────────────────────────
$result = ReturnModel::all(max(1, (int)(is_string($_GET['page'] ?? null) ? $_GET['page'] : 1)));
ob_start();
require FRONTEND_PATH . '/pages/returns/list.php';
renderView('', ['pageTitle' => 'Returns', 'content' => ob_get_clean()]);
