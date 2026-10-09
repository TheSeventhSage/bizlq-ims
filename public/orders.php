<?php
/**
 * Orders: requests sent from the business's public order page. The business confirms one into a sale (stock, ledger and
 * everything else then behave exactly as for a sale typed at the counter) or cancels it. Settings (switch the page on,
 * choose its address) are for people who can manage settings. Needs sales.record to work the list.
 */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
Permission::require('sales.record');

$tenantId = Tenant::id();
$userId   = (int)($_SESSION['user_id'] ?? 0);
$canSet   = Permission::can('settings.manage');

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
$qty     = static fn($v) => rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.');

ob_start(); ?>
<div class="max-w-4xl space-y-6">

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
    <div class="flex items-start justify-between gap-3">
      <div>
        <h2 class="text-sm font-semibold text-slate-800">Your order page</h2>
        <p class="text-sm text-slate-500 mt-1">Customers open this link, choose what they want and send you an order request. Nothing is paid on the page. You confirm each order here, and it becomes a sale.</p>
      </div>
      <span class="shrink-0 rounded-md px-2 py-1 text-xs font-bold <?= $enabled ? 'bg-green-100 text-green-800' : 'bg-slate-100 text-slate-600' ?>"><?= $enabled ? 'On' : 'Off' ?></span>
    </div>
    <?php if ($enabled): ?>
    <p class="mt-3 text-sm">Share this link: <a class="font-mono text-indigo-600 hover:underline break-all" href="<?= e($link) ?>" target="_blank" rel="noopener"><?= e($link) ?></a></p>
    <?php endif; ?>
    <?php if ($canSet): ?>
    <form method="POST" class="mt-4 grid gap-3 sm:grid-cols-2">
      <?= CSRF::field() ?>
      <input type="hidden" name="action" value="settings">
      <label class="flex items-center gap-2 text-sm sm:col-span-2"><input type="checkbox" name="orders_enabled" value="1" <?= (int)$t['orders_enabled'] === 1 ? 'checked' : '' ?>> Take orders on my order page</label>
      <div>
        <label for="order_slug" class="block text-xs font-medium text-slate-700 mb-1">Address name</label>
        <input id="order_slug" name="order_slug" maxlength="40" value="<?= e($suggest) ?>" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono" placeholder="mama-chidi-store">
        <p class="text-xs text-slate-400 mt-1">3 to 40 letters, numbers or hyphens.</p>
      </div>
      <div>
        <label for="order_intro" class="block text-xs font-medium text-slate-700 mb-1">Message at the top (optional)</label>
        <input id="order_intro" name="order_intro" maxlength="300" value="<?= e((string)($t['order_intro'] ?? '')) ?>" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm" placeholder="Open 8am to 8pm. Delivery within Aba.">
      </div>
      <div class="sm:col-span-2"><button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-semibold hover:bg-indigo-700">Save</button></div>
    </form>
    <?php endif; ?>
  </div>

  <div>
    <h2 class="text-sm font-semibold text-slate-800 mb-3">Waiting for you (<?= count($lists['waiting']) ?>)</h2>
    <?php if (!$lists['waiting']): ?>
      <p class="bg-white rounded-xl border border-slate-200 p-5 text-sm text-slate-500">No orders waiting.</p>
    <?php endif; ?>
    <div class="space-y-3">
      <?php foreach ($lists['waiting'] as $o): ?>
      <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-4">
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <p class="font-semibold text-slate-900"><?= e($o['customer_name']) ?> <span class="font-mono text-sm text-slate-500"><?= e($o['customer_phone']) ?></span></p>
            <p class="text-xs text-slate-500">Order <span class="font-mono font-semibold"><?= e($o['ref']) ?></span> · <?= e(date('d M, H:i', strtotime($o['created_at']))) ?></p>
          </div>
          <p class="font-mono font-bold text-lg"><?= money((int)$o['total_kobo']) ?></p>
        </div>
        <ul class="mt-3 divide-y divide-slate-100 text-sm">
          <?php foreach ($o['lines'] as $l): ?>
          <li class="flex justify-between gap-3 py-1.5"><span><?= e($l['product_name']) ?> x <?= e($qty($l['quantity'])) ?></span><span class="font-mono text-slate-600"><?= money((int)$l['line_total_kobo']) ?></span></li>
          <?php endforeach; ?>
        </ul>
        <?php if (!empty($o['note'])): ?><p class="mt-2 text-sm text-slate-600"><span class="font-semibold">Note:</span> <?= e($o['note']) ?></p><?php endif; ?>
        <div class="mt-4 flex flex-wrap gap-2">
          <form method="POST" data-confirm="Record this order as a sale now? Stock will be reduced.">
            <?= CSRF::field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
            <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg text-sm font-semibold hover:bg-indigo-700">Confirm as sale</button>
          </form>
          <a href="tel:<?= e($o['customer_phone']) ?>" class="px-4 py-2 border border-slate-300 rounded-lg text-sm font-semibold text-slate-700 hover:bg-slate-50">Call</a>
          <form method="POST" data-confirm="Cancel this order?">
            <?= CSRF::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
            <button class="px-4 py-2 border border-red-200 text-red-700 rounded-lg text-sm font-semibold hover:bg-red-50">Cancel order</button>
          </form>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if ($lists['done']): ?>
  <div>
    <h2 class="text-sm font-semibold text-slate-800 mb-3">Handled recently</h2>
    <div class="bg-white rounded-xl border border-slate-200 shadow-sm divide-y divide-slate-100">
      <?php foreach ($lists['done'] as $o): ?>
      <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm">
        <span><span class="font-mono font-semibold"><?= e($o['ref']) ?></span> · <?= e($o['customer_name']) ?></span>
        <span class="flex items-center gap-3">
          <span class="font-mono"><?= money((int)$o['total_kobo']) ?></span>
          <?php if ($o['status'] === 'confirmed' && $o['sale_id']): ?>
            <a class="text-indigo-600 hover:underline" href="<?= BASE_URL ?>/sales.php?action=view&id=<?= (int)$o['sale_id'] ?>">Sale #<?= (int)$o['sale_id'] ?></a>
          <?php else: ?><span class="text-slate-500">Cancelled</span><?php endif; ?>
        </span>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Orders', 'content' => $content]);
