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
    ob_start(); ?>
    <a href="<?= BASE_URL ?>/returns.php" class="text-sm text-indigo-600 hover:underline mb-4 inline-block">← Back to Returns</a>
    <div class="max-w-3xl mx-auto">
      <div class="flex items-start justify-between mb-5">
        <div>
          <h1 class="text-lg font-semibold text-slate-900">Return #<?= $ret['id'] ?></h1>
          <p class="text-sm text-slate-500">
            <?= e($ret['return_date']) ?> · against
            <a href="<?= BASE_URL ?>/sales.php?action=view&id=<?= $ret['sale_id'] ?>" class="text-indigo-600 hover:underline">Sale #<?= $ret['sale_id'] ?></a>
            <?= $ret['customer_name'] ? ' · ' . e($ret['customer_name']) : '' ?>
          </p>
        </div>
        <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $ret['refund_method'] === 'credit_note' ? 'bg-indigo-100 text-indigo-700' : 'bg-green-100 text-green-700' ?>">
          <?= $ret['refund_method'] === 'credit_note' ? 'Credit note' : 'Cash refund' ?>
        </span>
      </div>

      <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-4">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200"><tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Qty</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Net</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Tax</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($lines as $l): ?>
            <tr>
              <td class="px-4 py-3"><?= e($l['product_name']) ?></td>
              <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($l['quantity']) ?> <span class="text-xs text-slate-400"><?= e($l['unit']) ?></span></td>
              <td class="px-4 py-3 text-right"><?= money($l['line_net']) ?></td>
              <td class="px-4 py-3 text-right text-slate-500"><?= money($l['tax_amount']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
          <tfoot class="bg-slate-50 border-t border-slate-200 font-semibold">
            <tr><td colspan="2" class="px-4 py-3">Refunded</td>
              <td class="px-4 py-3 text-right"><?= money($ret['refund_net']) ?></td>
              <td class="px-4 py-3 text-right"><?= money($ret['refund_tax']) ?></td></tr>
            <tr><td colspan="3" class="px-4 py-3">Total refund (gross)</td>
              <td class="px-4 py-3 text-right text-red-600"><?= money($ret['refund_gross']) ?></td></tr>
          </tfoot>
        </table>
      </div>
      <?php if ($ret['reason']): ?><p class="text-sm text-slate-500">Reason: <?= e($ret['reason']) ?></p><?php endif; ?>
    </div>
    <?php
    renderView('', ['pageTitle' => 'Return #' . $ret['id'], 'content' => ob_get_clean()]);
    exit;
}

// ── New return ────────────────────────────────────────────────────────────────
if ($action === 'new') {
    $saleId = (int)($_GET['sale_id'] ?? 0);
    $sale   = $saleId ? SaleModel::find($saleId) : null;

    if (!$sale) {
        // Step 1 - choose the sale being returned against.
        $recent = SaleModel::all(['status' => 'completed'], 1);
        ob_start(); ?>
        <a href="<?= BASE_URL ?>/returns.php" class="text-sm text-indigo-600 hover:underline mb-4 inline-block">← Back to Returns</a>
        <div class="max-w-3xl mx-auto">
          <h1 class="text-lg font-semibold text-slate-900 mb-1">New return</h1>
          <p class="text-sm text-slate-500 mb-5">Choose the sale the goods came from. Sales from already-closed days are fine - the return posts to today.</p>
          <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
            <table class="w-full text-sm">
              <thead class="bg-slate-50 border-b border-slate-200"><tr>
                <th class="text-left px-4 py-3 font-medium text-slate-600">Sale</th>
                <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
                <th class="text-right px-4 py-3 font-medium text-slate-600">Total</th>
                <th class="text-right px-4 py-3 font-medium text-slate-600"></th>
              </tr></thead>
              <tbody class="divide-y divide-slate-100">
                <?php if (!$recent['data']): ?>
                <tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No completed sales to return against.</td></tr>
                <?php else: foreach ($recent['data'] as $s): ?>
                <tr>
                  <td class="px-4 py-3 font-mono font-medium">#<?= $s['id'] ?></td>
                  <td class="px-4 py-3 text-slate-600"><?= e($s['sale_date']) ?></td>
                  <td class="px-4 py-3 text-right"><?= money($s['gross_total'] ?: $s['revenue']) ?></td>
                  <td class="px-4 py-3 text-right"><a href="?action=new&sale_id=<?= $s['id'] ?>" class="px-3 py-1.5 bg-indigo-50 hover:bg-indigo-100 text-indigo-700 rounded-lg text-xs font-semibold">Return items</a></td>
                </tr>
                <?php endforeach; endif; ?>
              </tbody>
            </table>
            <?php if ($recent['pagination']['totalPages'] > 1): ?>
            <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($recent['pagination'], BASE_URL . '/returns.php?action=new') ?></div>
            <?php endif; ?>
          </div>
        </div>
        <?php
        renderView('', ['pageTitle' => 'New Return', 'content' => ob_get_clean()]);
        exit;
    }

    // Step 2 - pick lines + quantities + refund method.
    $lines      = ReturnModel::returnableLines($saleId);
    $anyLeft    = (bool)array_filter($lines, fn($l) => $l['returnable_qty'] > 0.005);
    $hasCust    = !empty($sale['customer_id']);
    ob_start(); ?>
    <a href="<?= BASE_URL ?>/returns.php?action=new" class="text-sm text-indigo-600 hover:underline mb-4 inline-block">← Choose a different sale</a>
    <div class="max-w-3xl mx-auto" x-data="{ method: '<?= $hasCust ? 'credit_note' : 'cash' ?>' }">
      <h1 class="text-lg font-semibold text-slate-900 mb-1">Return against Sale #<?= $sale['id'] ?></h1>
      <p class="text-sm text-slate-500 mb-5">Sold <?= e($sale['sale_date']) ?><?= $sale['sale_date'] !== date('Y-m-d') ? ' - this return posts to today (' . date('Y-m-d') . ')' : '' ?>.</p>

      <?php if (!$anyLeft): ?>
      <div class="bg-amber-50 border border-amber-200 rounded-xl p-4 text-sm text-amber-800">Every line on this sale has already been fully returned.</div>
      <?php else: ?>
      <form method="POST">
        <?= CSRF::field() ?><input type="hidden" name="sale_id" value="<?= $sale['id'] ?>">
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-4">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200"><tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Sold</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Already returned</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Returnable</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Return qty</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($lines as $l): ?>
              <tr class="<?= $l['returnable_qty'] <= 0.005 ? 'opacity-50' : '' ?>">
                <td class="px-4 py-3">
                  <div class="font-medium text-slate-900"><?= e($l['product_name']) ?></div>
                  <div class="text-xs text-slate-400"><?= money($l['net_unit_price']) ?> net each<?= (float)$l['tax_rate'] > 0 ? ' · ' . number_format((float)$l['tax_rate'], 2) . '% tax' : '' ?></div>
                </td>
                <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($l['quantity']) ?></td>
                <td class="px-4 py-3 text-right font-mono text-slate-500"><?= fmt_qty($l['returned_qty']) ?></td>
                <td class="px-4 py-3 text-right font-mono font-medium"><?= fmt_qty($l['returnable_qty']) ?></td>
                <td class="px-4 py-3 text-right">
                  <?php if ($l['returnable_qty'] > 0.005): ?>
                  <input type="number" name="lines[<?= $l['id'] ?>][quantity]" step="0.0001" min="0" max="<?= $l['returnable_qty'] ?>"
                         placeholder="0" class="w-24 px-2 py-1.5 border border-slate-300 rounded text-sm text-right">
                  <label class="mt-1 flex items-center justify-end gap-1 text-xs text-slate-500"><input type="checkbox" name="lines[<?= $l['id'] ?>][write_off]" value="1"> Damaged: write off</label>
                  <?php else: ?><span class="text-xs text-slate-400">-</span><?php endif; ?>
                </td>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
        </div>

        <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
          <div class="grid sm:grid-cols-2 gap-4">
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Refund method</label>
              <div class="flex gap-2">
                <label class="flex-1 flex items-center gap-2 px-3 py-2 border rounded-lg text-sm cursor-pointer" :class="method==='cash' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300'">
                  <input type="radio" name="refund_method" value="cash" x-model="method" class="text-indigo-600"> Cash refund
                </label>
                <label class="flex-1 flex items-center gap-2 px-3 py-2 border rounded-lg text-sm cursor-pointer <?= $hasCust ? '' : 'opacity-50' ?>" :class="method==='credit_note' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300'">
                  <input type="radio" name="refund_method" value="credit_note" x-model="method" <?= $hasCust ? '' : 'disabled' ?> class="text-indigo-600"> Credit note
                </label>
              </div>
              <?php if (!$hasCust): ?>
              <p class="text-xs text-slate-400 mt-1">Credit notes need a customer - this was an anonymous sale.</p>
              <?php else: ?>
              <p class="text-xs text-slate-500 mt-1" x-show="method==='credit_note'" x-cloak>Offsets what <?= e(CustomerModel::find((int)$sale['customer_id'])['name'] ?? 'the customer') ?> owes; any excess stays as credit.</p>
              <?php endif; ?>
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Reason</label>
              <input name="reason" maxlength="255" placeholder="e.g. Damaged on arrival" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            </div>
          </div>
        </div>

        <button type="submit" class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white font-semibold rounded-lg text-sm">Record return</button>
        <p class="text-xs text-slate-400 mt-2">Returned stock goes back into inventory and today's revenue and cost of goods are reversed accordingly.</p>
      </form>
      <?php endif; ?>
    </div>
    <?php
    renderView('', ['pageTitle' => 'New Return', 'content' => ob_get_clean()]);
    exit;
}

// ── List ──────────────────────────────────────────────────────────────────────
$result = ReturnModel::all(max(1, (int)($_GET['page'] ?? 1)));
ob_start(); ?>
<div class="max-w-5xl mx-auto">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Returns</h1><p class="text-sm text-slate-500">Goods coming back - restocked, with revenue reversed.</p></div>
    <a href="?action=new" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ New return</a>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Return</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Sale</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Customer</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Refund</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Amount</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$result['data']): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No returns recorded.</td></tr>
        <?php else: foreach ($result['data'] as $r): ?>
        <tr>
          <td class="px-4 py-3"><a href="?action=view&id=<?= $r['id'] ?>" class="font-mono font-medium text-indigo-600 hover:underline">#<?= $r['id'] ?></a></td>
          <td class="px-4 py-3 text-slate-600"><?= e($r['return_date']) ?></td>
          <td class="px-4 py-3"><a href="<?= BASE_URL ?>/sales.php?action=view&id=<?= $r['sale_id'] ?>" class="text-slate-600 hover:underline">#<?= $r['sale_id'] ?></a></td>
          <td class="px-4 py-3 text-slate-600"><?= e($r['customer_name'] ?? '-') ?></td>
          <td class="px-4 py-3"><span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $r['refund_method'] === 'credit_note' ? 'bg-indigo-100 text-indigo-700' : 'bg-green-100 text-green-700' ?>"><?= $r['refund_method'] === 'credit_note' ? 'Credit note' : 'Cash' ?></span></td>
          <td class="px-4 py-3 text-right font-medium text-red-600"><?= money($r['refund_gross']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if ($result['pagination']['totalPages'] > 1): ?>
    <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($result['pagination'], BASE_URL . '/returns.php?x=1') ?></div>
    <?php endif; ?>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Returns', 'content' => ob_get_clean()]);
