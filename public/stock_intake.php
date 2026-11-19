<?php
/**
 * Mobile scan-driven stock intake (backlog E1/E2). Scan a barcode with the camera, or type a
 * code/SKU, to identify a product; fill in only the fields that matter; save; scan the next one -
 * no per-item add -> record -> save round trip. Shares BatchModel::receiveStock() with the manual
 * "opening batch" form on batches.php. Works for both SMB and Enterprise tenants: receiveStock()
 * already branches on whether the product is batch-tracked, and BarcodeModel::resolve() falls
 * back to matching the product SKU even without the Enterprise-only barcodes feature.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// AJAX: resolve a scanned/typed code to a product.
if (isset($_GET['ajax']) && $_GET['ajax'] === 'scan') {
    $hit = BarcodeModel::resolve((string)($_GET['code'] ?? ''));
    jsonResponse($hit ? [
        'product_id'       => (int)$hit['product_id'],
        'name'             => $hit['name'],
        'unit'             => $hit['unit'],
        'is_batch_tracked' => (bool)$hit['is_batch_tracked'] && Tier::feature('batches'),
        'cost_price'       => ((int)$hit['cost_price']) / 100,   // naira for the form field
    ] : ['error' => 'No product matches that code.']);
}

// AJAX: record one intake (a single scan-and-save). Each save commits independently via
// BatchModel::receiveStock(), so there is no server-side "session" state to open/close.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['ajax'] ?? '') === 'receive') {
    CSRF::require();
    $pid  = (int)($_POST['product_id'] ?? 0);
    $qty  = Sanitize::decimal($_POST['quantity'] ?? 0);
    $code = Sanitize::string($_POST['code'] ?? '', 80) ?: null;
    $exp  = Sanitize::date($_POST['expiry_date'] ?? '') ?: null;
    $cost = Sanitize::money($_POST['unit_cost'] ?? 0);

    $product = ProductModel::find($pid);
    if (!$product) {
        jsonResponse(['success' => false, 'error' => 'Product not found.']);
    }

    $result = BatchModel::receiveStock($pid, $qty, $code, $exp, $cost);
    jsonResponse($result + ['product_name' => $product['name'], 'unit' => $product['unit']]);
}

$csrfToken = CSRF::token();

ob_start();
require FRONTEND_PATH . '/pages/stock/intake.php';
renderView('', ['pageTitle' => 'Add new stock', 'content' => ob_get_clean()]);
