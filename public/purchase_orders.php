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

$statusBadge = [
    'draft' => 'bg-slate-100 text-slate-600', 'sent' => 'bg-blue-100 text-blue-700',
    'partial' => 'bg-amber-100 text-amber-700', 'received' => 'bg-green-100 text-green-700',
    'cancelled' => 'bg-red-100 text-red-700',
];

// ── Detail view ──────────────────────────────────────────────────────────────────
$id = (int)($_GET['id'] ?? 0);
if ($id && ($po = PurchaseOrderModel::find($id))) {
    $lines = PurchaseOrderModel::lines($id);
    $grns  = PurchaseOrderModel::receipts($id);
    $canReceive = !in_array($po['status'], ['cancelled', 'received'], true);
    ob_start(); ?>
    <div class="max-w-4xl mx-auto">
      <a href="<?= BASE_URL ?>/purchase_orders.php" class="text-sm text-indigo-600 hover:underline">← All purchase orders</a>
      <div class="flex items-center justify-between mt-3 mb-5">
        <div>
          <h1 class="text-lg font-semibold text-slate-900">PO #<?= $po['id'] ?> · <?= e($po['supplier_name']) ?></h1>
          <p class="text-sm text-slate-500">Created <?= e(date('d M Y', strtotime($po['created_at']))) ?><?= $po['expected_date'] ? ' · expected ' . e(date('d M Y', strtotime($po['expected_date']))) : '' ?></p>
        </div>
        <span class="px-2.5 py-1 rounded text-xs font-semibold <?= $statusBadge[$po['status']] ?>"><?= ucfirst($po['status']) ?></span>
      </div>

      <form method="POST">
        <?= CSRF::field() ?><input type="hidden" name="id" value="<?= $po['id'] ?>">
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200"><tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Ordered</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Received</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Unit cost</th>
              <?php if ($canReceive): ?><th class="text-right px-4 py-3 font-medium text-slate-600">Receive now</th><?php endif; ?>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php foreach ($lines as $l): $out = (float)$l['quantity_ordered'] - (float)$l['quantity_received']; ?>
              <tr>
                <td class="px-4 py-3 font-medium text-slate-900"><?= e($l['product_name']) ?> <span class="text-xs text-slate-400"><?= e($l['unit']) ?></span></td>
                <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($l['quantity_ordered']) ?></td>
                <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($l['quantity_received']) ?></td>
                <td class="px-4 py-3 text-right font-mono"><?= CURRENCY_SYMBOL ?><?= Money::format((int)$l['unit_cost']) ?></td>
                <?php if ($canReceive): ?>
                <td class="px-4 py-3 text-right align-top">
                  <?php if ($out > 0.0001): ?>
                  <input type="number" name="recv[<?= $l['id'] ?>]" step="0.0001" min="0" max="<?= $out ?>" placeholder="0"
                         class="w-24 px-2 py-1 border border-slate-300 rounded text-sm text-right">
                  <div class="text-[11px] text-slate-400">of <?= number_format($out, 2) ?><?= (float)($l['uom_factor'] ?? 1) != 1.0 ? ' × ' . rtrim(rtrim(number_format((float)$l['uom_factor'],2),'0'),'.') : '' ?></div>
                  <?php if (BatchModel::isTracked((int)$l['product_id'])): ?>
                  <div class="mt-1 flex flex-col gap-1">
                    <input type="text" name="batch[<?= $l['id'] ?>][code]" placeholder="Batch code" maxlength="80" class="w-32 px-2 py-1 border border-slate-300 rounded text-xs">
                    <input type="date" name="batch[<?= $l['id'] ?>][expiry]" title="Expiry date" class="w-32 px-2 py-1 border border-slate-300 rounded text-xs">
                  </div>
                  <?php endif; ?>
                  <?php else: ?><span class="text-xs text-green-600">✓ done</span><?php endif; ?>
                </td>
                <?php endif; ?>
              </tr>
              <?php endforeach; ?>
            </tbody>
          </table>
          <div class="px-4 py-3 flex items-center justify-between border-t border-slate-100 bg-slate-50">
            <span class="text-sm text-slate-500">Subtotal</span>
            <span class="text-sm font-semibold text-slate-800"><?= CURRENCY_SYMBOL ?><?= Money::format((int)$po['subtotal']) ?></span>
          </div>
        </div>

        <div class="flex flex-wrap items-center gap-3 mt-4">
          <?php if ($canReceive): ?>
          <?php if (Tier::feature('locations')): ?>
          <select name="location_id" aria-label="Receive into" class="px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
            <?php foreach (LocationModel::all(null, true) as $loc): ?><option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option><?php endforeach; ?>
          </select>
          <?php endif; ?>
          <input type="text" name="note" placeholder="Receipt note (optional)" maxlength="255" class="flex-1 min-w-[12rem] px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <button type="submit" name="action" value="receive" class="px-5 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-semibold">Receive goods</button>
          <?php endif; ?>
          <?php if ($po['status'] === 'draft'): ?>
          <button type="submit" name="action" value="send" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold">Mark as sent</button>
          <?php endif; ?>
          <?php if ($canReceive): ?>
          <button type="submit" name="action" value="cancel" data-confirm="Cancel this purchase order?" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-medium">Cancel PO</button>
          <?php endif; ?>
        </div>
      </form>

      <?php if ($grns): ?>
      <div class="mt-6">
        <h2 class="text-sm font-semibold text-slate-700 mb-2">Goods receipts</h2>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm divide-y divide-slate-100">
          <?php foreach ($grns as $g): ?>
          <div class="px-4 py-3 flex items-center justify-between text-sm">
            <span class="text-slate-700">GRN #<?= $g['id'] ?><?= $g['note'] ? ' - ' . e($g['note']) : '' ?></span>
            <span class="text-slate-400 text-xs"><?= e(date('d M Y H:i', strtotime($g['created_at']))) ?></span>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>
    </div>
    <?php
    renderView('', ['pageTitle' => 'PO #' . $po['id'], 'content' => ob_get_clean()]);
    exit;
}

// ── List + create ────────────────────────────────────────────────────────────────
$page      = max(1, (int)($_GET['page'] ?? 1));
$result    = PurchaseOrderModel::all([], $page);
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
ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="poForm()">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Purchase Orders</h1><p class="text-sm text-slate-500">Order stock and receive it into inventory.</p></div>
    <button @click="open=!open" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ New PO</button>
  </div>

  <div x-show="open" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <?php if (!$suppliers): ?>
    <p class="text-sm text-slate-500">Add a <a href="<?= BASE_URL ?>/suppliers.php" class="text-indigo-600 hover:underline">supplier</a> first.</p>
    <?php else: ?>
    <form method="POST" class="space-y-4">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div class="grid sm:grid-cols-3 gap-3">
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Supplier *</label>
          <select name="supplier_id" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
            <?php foreach ($suppliers as $s): ?><option value="<?= $s['id'] ?>"><?= e($s['name']) ?></option><?php endforeach; ?>
          </select></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Expected date</label><input type="date" name="expected_date" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
        <div><label class="block text-xs font-medium text-slate-600 mb-1">Note</label><input name="note" maxlength="255" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      </div>
      <div>
        <div class="flex items-center justify-between mb-2"><span class="text-xs font-medium text-slate-600">Lines</span><button type="button" @click="addLine()" class="text-xs font-semibold text-indigo-600">+ Add line</button></div>
        <template x-for="(line, i) in lines" :key="i">
          <div class="grid grid-cols-12 gap-2 mb-2 items-center">
            <select :name="'product_id['+i+']'" class="<?= $poUomEnabled ? 'col-span-4' : 'col-span-6' ?> px-2 py-1.5 border border-slate-300 rounded text-sm bg-white" x-model="line.pid">
              <option value="">Product…</option>
              <?php foreach ($products as $p): ?><option value="<?= $p['id'] ?>" data-cost="<?= Money::input((int)$p['cost_price']) ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
            </select>
            <?php if ($poUomEnabled): ?>
            <select :name="'uom_id['+i+']'" class="col-span-2 px-2 py-1.5 border border-slate-300 rounded text-sm bg-white" x-model="line.uom" x-show="(uoms[line.pid]||[]).length" x-cloak>
              <option value="">base unit</option>
              <template x-for="u in (uoms[line.pid]||[])" :key="u.id"><option :value="u.id" x-text="u.name"></option></template>
            </select>
            <?php endif; ?>
            <input :name="'quantity['+i+']'" type="number" step="0.0001" min="0" placeholder="Qty" class="col-span-2 px-2 py-1.5 border border-slate-300 rounded text-sm text-right" x-model="line.qty">
            <input :name="'unit_cost['+i+']'" type="number" step="0.01" min="0" placeholder="Cost" class="col-span-<?= $poUomEnabled ? '3' : '3' ?> px-2 py-1.5 border border-slate-300 rounded text-sm text-right" x-model="line.cost">
            <button type="button" @click="removeLine(i)" class="col-span-1 text-slate-400 hover:text-red-600">✕</button>
          </div>
        </template>
      </div>
      <button type="submit" class="px-5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create draft PO</button>
    </form>
    <?php endif; ?>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">PO</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Supplier</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Lines</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Subtotal</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Created</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$result['data']): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No purchase orders yet.</td></tr>
        <?php else: foreach ($result['data'] as $po): ?>
        <tr class="hover:bg-slate-50 cursor-pointer" data-href="<?= BASE_URL ?>/purchase_orders.php?id=<?= $po['id'] ?>">
          <td class="px-4 py-3 font-medium text-indigo-600">PO #<?= $po['id'] ?></td>
          <td class="px-4 py-3 text-slate-700"><?= e($po['supplier_name']) ?></td>
          <td class="px-4 py-3 text-right text-slate-600"><?= (int)$po['line_count'] ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= CURRENCY_SYMBOL ?><?= Money::format((int)$po['subtotal']) ?></td>
          <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= $statusBadge[$po['status']] ?>"><?= ucfirst($po['status']) ?></span></td>
          <td class="px-4 py-3 text-slate-500"><?= e(date('d M Y', strtotime($po['created_at']))) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?= paginationHtml($result['pagination'], BASE_URL . '/purchase_orders.php?x=1') ?>
</div>
<script nonce="<?= csp_nonce() ?>">
function poForm(){
  return {
    open: false,
    uoms: <?= json_encode((object)$poUomMap) ?>,
    lines: [{pid:'', qty:'', cost:'', uom:''}],
    addLine(){ this.lines.push({pid:'', qty:'', cost:'', uom:''}); },
    removeLine(i){ this.lines.splice(i,1); if(!this.lines.length) this.addLine(); },
  };
}
document.addEventListener('alpine:init', () => Alpine.data('poForm', poForm));
</script>
<?php
renderView('', ['pageTitle' => 'Purchase Orders', 'content' => ob_get_clean()]);
