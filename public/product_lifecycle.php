<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
Plan::requirePro(); // Pro-only analytics (FR-PLAN-02)

$tenantId  = Tenant::id();
$productId = Sanitize::int($_GET['product_id'] ?? 0);
$products  = ProductModel::allActive();

// ── State A: no product chosen - selector ────────────────────────────────────────
if (!$productId) {
    ob_start();
    require FRONTEND_PATH . '/pages/stock/lifecycle_pick.php';
    renderView('', ['pageTitle' => 'Product lifecycle', 'content' => ob_get_clean()]);
    exit;
}

// ── State B: product chosen ──────────────────────────────────────────────────────
$product = ProductModel::find($productId);
if (!$product) {
    http_response_code(404);
    require VIEW_PATH . '/errors/404.php';
    exit;
}

$sum      = ProductLifecycleModel::summary($tenantId, $productId, $product['created_at']);
$tlPage   = max(1, (int)($_GET['p'] ?? 1));
$timeline = ProductLifecycleModel::dailyTimeline($tenantId, $productId, $tlPage);
$tlBase   = BASE_URL . '/product_lifecycle.php?product_id=' . $productId;
$margin   = ($product['cost_price'] > 0)
            ? round(($product['selling_price'] - $product['cost_price']) / $product['cost_price'] * 100, 1) : 0;

$moves = InventoryModel::movements($productId, [], 1);

ob_start();
require FRONTEND_PATH . '/pages/stock/lifecycle.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Product lifecycle - ' . $product['name'], 'content' => $content]);
