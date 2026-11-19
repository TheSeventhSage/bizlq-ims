<?php
/**
 * Units, SKU & barcodes per product (FR-UOM-01, FR-SKU-01, FR-BATCH-01 toggle).
 * Enterprise-tier; requires 'products.manage'. Kept separate from products.php so the shared
 * SMB catalogue path is untouched (INV-1).
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Units & barcodes are an Enterprise feature.'); redirect('index.php'); }

$pid = (int)($_GET['product'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $pid    = (int)($_POST['product_id'] ?? 0);
    $action = $_POST['action'] ?? '';
    $product = ProductModel::find($pid);
    if (!$product) { Flash::error('Product not found.'); redirect('product_units.php'); }

    if ($action === 'save_identity') {
        [$ok, $e] = BarcodeModel::setSku($pid, Sanitize::string($_POST['sku'] ?? '', 64));
        if ($ok && Tier::feature('batches')) {
            Database::query('UPDATE products SET is_batch_tracked = ? WHERE id = ? AND tenant_id = ?',
                [isset($_POST['is_batch_tracked']) ? 1 : 0, $pid, Tenant::id()]);
        }
        $ok ? Flash::success('Product identity saved.') : Flash::error($e);
    } elseif ($action === 'add_uom') {
        [$ok, $e] = UomModel::create($pid, Sanitize::string($_POST['name'] ?? '', 50), (string)($_POST['factor'] ?? ''));
        $ok ? Flash::success('Unit added.') : Flash::error($e);
    } elseif ($action === 'del_uom') {
        [$ok, $e] = UomModel::delete((int)($_POST['uom_id'] ?? 0));
        $ok ? Flash::success('Unit removed.') : Flash::error($e);
    } elseif ($action === 'add_barcode') {
        [$ok, $e] = BarcodeModel::create($pid, Sanitize::string($_POST['barcode'] ?? '', 64), ((int)($_POST['uom_id'] ?? 0)) ?: null);
        $ok ? Flash::success('Barcode added.') : Flash::error($e);
    } elseif ($action === 'del_barcode') {
        BarcodeModel::delete((int)($_POST['barcode_id'] ?? 0));
        Flash::success('Barcode removed.');
    }
    redirect('product_units.php?product=' . $pid);
}

$products = ProductModel::allActive();
$product  = $pid ? ProductModel::find($pid) : null;
$uoms     = $product ? UomModel::forProduct($pid) : [];
$barcodes = $product ? BarcodeModel::forProduct($pid) : [];
$batchOn  = Tier::feature('batches');

ob_start();
require FRONTEND_PATH . '/pages/buying/units.php';
renderView('', ['pageTitle' => 'Units & Barcodes', 'content' => ob_get_clean()]);
