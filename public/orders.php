<?php
/**
 * Orders: requests sent from the business's public order page. The business confirms one into a sale (stock, ledger and
 * everything else then behave exactly as for a sale typed at the counter) or cancels it. Settings (switch the page on,
 * choose its address) are for people who can manage settings. Needs sales.record to work the list.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$tenantId = Tenant::id();
$userId   = (int)($_SESSION['user_id'] ?? 0);
$canSet   = Permission::can('orders.settings');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $act = $_POST['action'] ?? '';
    $id  = Sanitize::int($_POST['id'] ?? 0);

    if ($act === 'confirm') {
        if (!ReconPolicy::salesAllowed()) {
            Flash::error('No active business day. Open the day from the dashboard before confirming an order.');
        } else {
            $r = OrderModel::confirm($id, $tenantId, $userId);
            if ($r['ok']) {
                AuditModel::log('order.confirm', 'order', $id, null, ['sale_id' => $r['sale_id']], $tenantId);
                Flash::success("Order confirmed as sale #{$r['sale_id']}.");
                redirect('sales.php?action=view&id=' . $r['sale_id']);
            }
            Flash::error($r['error']);
        }
    } elseif ($act === 'cancel') {
        if (OrderModel::cancel($id, $tenantId, $userId)) {
            AuditModel::log('order.cancel', 'order', $id, null, null, $tenantId);
            Flash::success('Order cancelled.');
        } else {
            Flash::error('That order was already handled.');
        }
    } elseif ($act === 'settings' && $canSet) {
        $slug = trim((string)($_POST['order_slug'] ?? ''));
        $res  = OrderModel::saveSettings($tenantId, !empty($_POST['orders_enabled']), $slug, (string)($_POST['order_intro'] ?? ''));
        if ($res['ok']) {
            AuditModel::log('order.settings', 'tenant', $tenantId, null, ['enabled' => !empty($_POST['orders_enabled']), 'slug' => $slug], $tenantId);
            Flash::success('Order page settings saved.');
        } else {
            Flash::error($res['error']);
        }
    }
    redirect('orders.php');
}

$t       = Database::fetchOne('SELECT business_name, order_slug, orders_enabled, order_intro FROM tenants WHERE id = ?', [$tenantId]);
$lists   = OrderModel::listFor($tenantId);
$enabled = (int)$t['orders_enabled'] === 1 && !empty($t['order_slug']);
$link    = !empty($t['order_slug']) ? BASE_URL . '/order.php?b=' . rawurlencode($t['order_slug']) : '';
$suggest = $t['order_slug'] ?: OrderModel::slugify((string)$t['business_name']);
$qty     = static fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');

ob_start();
require FRONTEND_PATH . '/pages/orders/orders.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Online orders', 'content' => $content]);
