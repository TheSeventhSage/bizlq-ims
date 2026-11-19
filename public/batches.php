<?php
/**
 * Batches & expiry (FR-BATCH-01/02). Enterprise-tier; requires 'inventory.manage'.
 * Lists batches, flags near-expiry stock, and lets you register an opening/adjustment batch for a
 * batch-tracked product (which adds stock via a typed adjustment so on-hand stays consistent).
 * Batches are normally born from goods receipts (Purchasing); this is the manual entry point.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise() || !Tier::feature('batches')) { Flash::error('Batch tracking is an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'add_batch') {
    CSRF::require();
    $pid   = (int)($_POST['product_id'] ?? 0);
    $code  = Sanitize::string($_POST['code'] ?? '', 80);
    $exp   = Sanitize::date($_POST['expiry_date'] ?? '') ?: null;
    $qty   = Sanitize::decimal($_POST['quantity'] ?? 0);
    $cost  = Sanitize::money($_POST['unit_cost'] ?? 0);
    $product = ProductModel::find($pid);

    if (!$product) {
        Flash::error('Product not found.');
    } elseif (!BatchModel::isTracked($pid)) {
        Flash::error('That product is not batch-tracked. Enable it on the Units & Barcodes page first.');
    } else {
        $result = BatchModel::receiveStock($pid, $qty, $code, $exp, $cost);
        $result['success'] ? Flash::success('Batch added.') : Flash::error($result['error']);
    }
    redirect('batches.php');
}

$expiring   = BatchModel::expiring(30);
$result     = BatchModel::all(max(1, (int)($_GET['page'] ?? 1)));
$tracked    = array_filter(ProductModel::allActive(), fn($p) => (int)($p['is_batch_tracked'] ?? 0) === 1);

$pg = $result['pagination'];

ob_start();
require FRONTEND_PATH . '/pages/buying/batches.php';
renderView('', ['pageTitle' => 'Batches', 'content' => ob_get_clean()]);
