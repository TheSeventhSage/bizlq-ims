<?php
/** Purchase Orders + goods receipts (FR-PUR-02/03). Enterprise-tier; 'purchasing.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Purchasing is an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'create') {
        $lines = [];
        foreach (($_POST['product_id'] ?? []) as $i => $pid) {
            $lines[] = ['product_id' => (int)$pid, 'quantity' => (float)($_POST['quantity'][$i] ?? 0), 'unit_cost' => Sanitize::money($_POST['unit_cost'][$i] ?? 0),
                        'uom_id' => ((int)($_POST['uom_id'][$i] ?? 0)) ?: null];
        }
        [$ok, $res] = PurchaseOrderModel::create(
            (int)($_POST['supplier_id'] ?? 0),
            Sanitize::string($_POST['note'] ?? '', 255),
            Sanitize::date($_POST['expected_date'] ?? '') ?: null,
            $lines
        );
        $ok ? Flash::success('Purchase order created.') : Flash::error($res);
        redirect($ok ? 'purchase_orders.php?id=' . $res : 'purchase_orders.php');
    }
    if ($action === 'send' || $action === 'cancel') {
        [$ok, $e] = PurchaseOrderModel::setStatus((int)$_POST['id'], $action === 'send' ? 'sent' : 'cancelled');
        $ok ? Flash::success('Updated.') : Flash::error($e);
        redirect('purchase_orders.php?id=' . (int)$_POST['id']);
    }
    if ($action === 'receive') {
        $recv = [];
        foreach (($_POST['recv'] ?? []) as $lineId => $qty) { if ((float)$qty > 0) $recv[(int)$lineId] = (float)$qty; }
        $batchInfo = [];
        foreach (($_POST['batch'] ?? []) as $lineId => $b) {
            $batchInfo[(int)$lineId] = [
                'code'   => Sanitize::string($b['code'] ?? '', 80),
                'expiry' => Sanitize::date($b['expiry'] ?? '') ?: null,
            ];
        }
        [$ok, $e] = PurchaseOrderModel::receive((int)$_POST['id'], $recv, Sanitize::string($_POST['note'] ?? '', 255), null, $batchInfo, Tier::feature('locations') && !empty($_POST['location_id']) ? (int)$_POST['location_id'] : null);
        $ok ? Flash::success('Goods received - stock updated.') : Flash::error($e);
        redirect('purchase_orders.php?id=' . (int)$_POST['id']);
    }
    redirect('purchase_orders.php');
}

$statusTone = ['draft' => 'neutral', 'sent' => 'info', 'partial' => 'warning', 'received' => 'success', 'cancelled' => 'danger'];

// ── Detail view ──────────────────────────────────────────────────────────────────
$id = (int)($_GET['id'] ?? 0);
if ($id && ($po = PurchaseOrderModel::find($id))) {
    $lines = PurchaseOrderModel::lines($id);
    $grns  = PurchaseOrderModel::receipts($id);
    $canReceive = !in_array($po['status'], ['cancelled', 'received'], true);
    ob_start();
    require FRONTEND_PATH . '/pages/buying/po_detail.php';
    renderView('', ['pageTitle' => 'PO #' . $po['id'], 'content' => ob_get_clean()]);
    exit;
}

// ── List + create ────────────────────────────────────────────────────────────────
if (isset($_GET['new'])) {
    $suppliers = SupplierModel::all(null, true);
    $products  = ProductModel::allActive();
    // FR-UOM-01: per-product alternate units, so a PO can be ordered in cartons.
    $poUomEnabled = Tier::feature('uom');
    $poUomMap     = [];
    if ($poUomEnabled) {
        $uomRows = UomModel::allByProduct();
        foreach ($products as $p) {
            $rows = $uomRows[(int)$p['id']] ?? [];
            if ($rows) $poUomMap[$p['id']] = array_map(fn($u) => ['id'=>(int)$u['id'],'name'=>$u['name']], $rows);
        }
    }
    ob_start();
    require FRONTEND_PATH . '/pages/buying/po_new.php';
    renderView('', ['pageTitle' => 'New purchase order', 'content' => ob_get_clean()]);
    exit;
}

$page      = max(1, (int)($_GET['page'] ?? 1));
$result    = PurchaseOrderModel::all([], $page);
$pg        = $result['pagination'];

ob_start();
require FRONTEND_PATH . '/pages/buying/po_list.php';
renderView('', ['pageTitle' => 'Purchase Orders', 'content' => ob_get_clean()]);
