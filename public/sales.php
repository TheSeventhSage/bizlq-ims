<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
$canMoney = Permission::can('financials.view');

// FR-RECON-10: in continuous mode (Enterprise) sales are never gated on an open day; in daily mode
// (SMB default) they are. $dayOpen drives whether recording is allowed and the UI copy.
$dayOpen = ReconPolicy::salesAllowed();
// Customer sync: the phone and name fields exist only while the integration is on for this business.
$crmOn = Crm::tenantEnabled();

// AJAX: get product details
if (isset($_GET['ajax']) && $_GET['ajax'] === 'product' && isset($_GET['pid'])) {
    $p = ProductModel::find((int)$_GET['pid']);
    jsonResponse($p ? [
        'id'            => $p['id'],
        'name'          => $p['name'],
        'unit'          => $p['unit'],
        'selling_price' => $p['selling_price'],
        'cost_price'    => $canMoney ? $p['cost_price'] : null,
        'quantity'      => $p['quantity'],
    ] : ['error' => 'Not found']);
}

// AJAX: resolve a scanned barcode/SKU to a product + the unit it sells in (FR-SKU-02).
if (isset($_GET['ajax']) && $_GET['ajax'] === 'scan' && Tier::feature('barcodes')) {
    $hit = BarcodeModel::resolve((string)($_GET['code'] ?? ''));
    jsonResponse($hit ? [
        'product_id' => (int)$hit['product_id'],
        'uom_id'     => $hit['uom_id'] ? (int)$hit['uom_id'] : null,
    ] : ['error' => 'No product matches that code.']);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $postAction = $_POST['action'] ?? '';

    if ($postAction === 'create_sale') {
        if (!$dayOpen) {
            Flash::error('No active business day. Open the day from the dashboard before recording sales.');
            redirect('sales.php');
        }
        $date  = Sanitize::date($_POST['sale_date'] ?? date('Y-m-d')) ?? date('Y-m-d');
        $notes = Sanitize::string($_POST['notes'] ?? '');
        $items = [];
        foreach ($_POST['items'] ?? [] as $item) {
            if (empty($item['product_id']) || empty($item['quantity'])) continue;
            $items[] = [
                'product_id' => Sanitize::int($item['product_id']),
                'quantity'   => Sanitize::decimal($item['quantity']),
                'unit_price' => Sanitize::money($item['unit_price']),
                // FR-TAX-04: line discount. Ignored unless the tax/discount feature is on.
                'discount'   => Tier::feature('tax') ? Sanitize::money($item['discount'] ?? 0) : 0,
                // FR-UOM-01: the unit the qty/price were entered in. Ignored unless UoM is on.
                'uom_id'     => Tier::feature('uom') ? (((int)($item['uom_id'] ?? 0)) ?: null) : null,
                'free'       => !empty($_POST['free_items']),
            ];
        }
        // FR-CUST-02/03: Enterprise tenants may attribute the sale to a customer and mark it
        // a credit sale (raising a receivable). Ignored entirely for SMB (opts stays empty).
        $opts = ['idem_key' => Sanitize::string($_POST['idem_key'] ?? '', 64)];
        $method = (string)($_POST['payment_method'] ?? 'cash');
        if (!in_array($method, ['cash', 'pos', 'transfer', 'ussd'], true)) $method = 'cash';
        $opts['method'] = $method;
        if (Tier::feature('customers') && !empty($_POST['customer_id'])) {
            $opts['customer_id'] = Sanitize::int($_POST['customer_id']);
            $opts['credit']      = ($_POST['payment_type'] ?? 'cash') === 'credit';
            $opts['due_date']    = Sanitize::date($_POST['due_date'] ?? '') ?: null;
            $opts['credit_override'] = !empty($_POST['credit_override']);
        }
        if (Tier::feature('tax') && !empty($_POST['order_discount'])) {
            $opts['order_discount'] = Sanitize::money($_POST['order_discount']);
        }
        if (Tier::feature('locations') && !empty($_POST['location_id'])) {
            $opts['location_id'] = Sanitize::int($_POST['location_id']);
        }
        if ($crmOn) {
            $opts['customer_phone'] = Sanitize::string($_POST['customer_phone'] ?? '', 30);
            $opts['customer_name']  = Sanitize::string($_POST['customer_name'] ?? '', 160);
        }
        if (empty($items)) {
            Flash::error('Add at least one product to the sale.');
        } else {
            $result = SaleModel::create($date, $items, $notes, $opts);
            if ($result['success']) {
                // "Don't show this confirmation again" (backlog): set from the pre-save preview
                // modal's checkbox, carried through as a plain hidden field on the real submit.
                if (!empty($_POST['hide_preview_again'])) {
                    UserModel::setHideSummaryModal((int)($_SESSION['user_id'] ?? 0), true);
                }
                $msg = "Sale #{$result['sale_id']} recorded successfully.";
                if (!empty($result['invoice_id'])) $msg .= ' Invoice raised.';
                Flash::success($msg);
                redirect('sales.php?action=receipt&id=' . $result['sale_id']);
            } else {
                Flash::error($result['error']);
            }
        }
    }

    if ($postAction === 'void') {
        $id     = Sanitize::int($_POST['sale_id'] ?? 0);
        $result = SaleModel::void($id);
        $result['success'] ? Flash::success("Sale #{$id} voided.") : Flash::error($result['error']);
        redirect('sales.php');
    }

    // Add/append a note to a sale after the fact (backlog): the always-visible note form on the
    // sale detail page.
    if ($postAction === 'save_note') {
        $id   = Sanitize::int($_POST['sale_id'] ?? 0);
        $note = Sanitize::string($_POST['note'] ?? '', 500);
        SaleModel::appendNote($id, $note);
        redirect('sales.php?action=view&id=' . $id);
    }
}

$action = $_GET['action'] ?? 'list';

// New sales can only be recorded while a business day is open.
if ($action === 'new' && !$dayOpen) {
    Flash::error('No active business day. Open the day from the dashboard before recording sales.');
    redirect('sales.php');
}

if ($action === 'new') {
    $allProducts = ProductModel::allActive();
    $custEnabled = Tier::feature('customers');
    $customers   = $custEnabled ? CustomerModel::all(null, true) : [];
    // FR-TAX-03: resolve each product's effective rate once, for the live totals below.
    $taxEnabled  = Tier::feature('tax');
    $taxRates    = [];
    if ($taxEnabled) {
        foreach ($allProducts as $p) $taxRates[$p['id']] = Ims\Modules\Tax\TaxService::resolve(Tenant::id(), (int)$p['id'])['rate'];
    }
    // FR-UOM-01 / FR-SKU-02: per-product alternate units + whether scanning is available.
    $uomEnabled  = Tier::feature('uom');
    $scanEnabled = Tier::feature('barcodes');
    $uomMap      = [];
    if ($uomEnabled) {
        $uomRows = UomModel::allByProduct();
        foreach ($allProducts as $p) {
            $rows = $uomRows[(int)$p['id']] ?? [];
            if ($rows) $uomMap[$p['id']] = array_map(fn($u) => ['id'=>(int)$u['id'],'name'=>$u['name'],'factor'=>(float)$u['factor']], $rows);
        }
    }
    // FR-LOC-04: with more than one location, the sale is made AT one (default Main) and availability
    // on the screen follows the choice.
    $saleLocs   = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
    $locChoice  = count($saleLocs) > 1 || (Permission::allowedLocationIds() !== null && count($saleLocs) >= 1);
    // The default is Main, unless the user is restricted to other locations: then their first.
    $mainLocId  = (int)(LocationModel::mainId() ?? 0);
    if ($saleLocs && !in_array($mainLocId, array_map(fn($l) => (int)$l['id'], $saleLocs), true)) $mainLocId = (int)$saleLocs[0]['id'];
    $stockMatrix = $locChoice ? LocationModel::stockMatrix() : [];
    // Pre-save confirmation preview (backlog): skip it if this user has permanently dismissed it.
    $me          = UserModel::find((int)($_SESSION['user_id'] ?? 0));
    $skipPreview = !empty($me['hide_sale_summary_modal']);
    ob_start(); ?>
    <a href="<?= BASE_URL ?>/sales.php" class="text-sm text-blue-600 hover:underline mb-4 inline-block">← Back to Sales</a>
    <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6 max-w-3xl">
      <form method="POST" id="sale-form">
        <?= CSRF::field() ?>
        <input type="hidden" name="action" value="create_sale">
        <input type="hidden" name="hide_preview_again" id="hide-preview-again" value="">
        <input type="hidden" name="idem_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
        <div class="grid grid-cols-2 gap-4 mb-6">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Sale Date</label>
            <input type="date" name="sale_date" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>"
                   class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Notes</label>
            <input type="text" name="notes" maxlength="500" placeholder="Optional"
                   class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          </div>
          <div class="col-span-2 flex flex-wrap gap-4 text-xs text-slate-600">
            <label class="inline-flex items-center gap-2"><input type="checkbox" name="free_items" value="1"> This sale includes a free item</label>
            <?php if (Permission::can('credit.override')): ?><label class="inline-flex items-center gap-2"><input type="checkbox" name="credit_override" value="1"> Allow over the credit limit (recorded)</label><?php endif; ?>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1" for="pay_method">Paid by</label>
            <select id="pay_method" name="payment_method" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
              <option value="cash">Cash</option><option value="pos">POS</option><option value="transfer">Bank transfer</option><option value="ussd">USSD</option>
            </select>
          </div>
        </div>

        <?php if ($crmOn): ?>
        <!-- Customer sync: who bought. Optional; typing a phone fills the name from past sales (and the Customers app). -->
        <div class="grid grid-cols-2 gap-4 mb-6">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Customer phone <span class="text-slate-400 font-normal">(optional)</span></label>
            <input type="tel" name="customer_phone" id="customer-phone" maxlength="30" autocomplete="off" placeholder="0803 123 4567"
                   data-crm-lookup="<?= BASE_URL ?>/customer_lookup.php" data-crm-name="customer-name" data-crm-label="crm-label"
                   class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
            <p id="crm-label" class="text-xs text-slate-500 mt-1 h-4"></p>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Customer name <span class="text-slate-400 font-normal">(optional)</span></label>
            <input type="text" name="customer_name" id="customer-name" maxlength="160" placeholder="Fills in when the number is known"
                   class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          </div>
        </div>
        <script src="<?= BASE_URL ?>/assets/js/crm_lookup.js" defer></script>
        <?php endif; ?>

        <?php if ($locChoice): ?>
        <div class="mb-6">
          <label class="block text-xs font-medium text-slate-700 mb-1">Sell from <span class="text-slate-400 font-normal">(stock leaves this location)</span></label>
          <select name="location_id" id="sale-location" data-change="locationChanged"
                  class="w-full sm:w-72 px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
            <?php foreach ($saleLocs as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (int)$l['id'] === $mainLocId ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
          </select>
        </div>
        <?php endif; ?>

        <?php if ($custEnabled): ?>
        <!-- FR-CUST-02/03: attribute to a customer + optional credit terms (Enterprise). -->
        <div class="grid grid-cols-2 gap-4 mb-6" x-data="{ pay: 'cash' }">
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Customer <span class="text-slate-400 font-normal">(recommended - who's this sale for?)</span></label>
            <select name="customer_id" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm bg-white">
              <option value="">Walk-in customer (not attributed)</option>
              <?php foreach ($customers as $c): ?><option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
            </select>
            <?php if (!$customers): ?><p class="text-xs text-slate-400 mt-1">No customers yet - <a href="<?= BASE_URL ?>/customers.php" class="text-indigo-600 hover:underline">add one</a>.</p><?php endif; ?>
          </div>
          <div>
            <label class="block text-xs font-medium text-slate-700 mb-1">Payment</label>
            <div class="flex gap-2">
              <label class="flex-1 flex items-center gap-2 px-3 py-2 border rounded-lg text-sm cursor-pointer" :class="pay==='cash' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300'">
                <input type="radio" name="payment_type" value="cash" x-model="pay" class="text-indigo-600"> Cash / paid now
              </label>
              <label class="flex-1 flex items-center gap-2 px-3 py-2 border rounded-lg text-sm cursor-pointer" :class="pay==='credit' ? 'border-indigo-500 bg-indigo-50' : 'border-slate-300'">
                <input type="radio" name="payment_type" value="credit" x-model="pay" class="text-indigo-600"> Credit (invoice)
              </label>
            </div>
            <div x-show="pay==='credit'" x-cloak class="mt-2">
              <label class="block text-xs font-medium text-slate-700 mb-1">Due date <span class="text-slate-400 font-normal">(optional)</span></label>
              <input type="date" name="due_date" min="<?= date('Y-m-d') ?>" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
              <p class="text-xs text-amber-600 mt-1">A credit sale raises an unpaid invoice - pick a customer above.</p>
            </div>
          </div>
        </div>
        <?php endif; ?>

        <!-- Line items -->
        <div class="mb-4">
          <div class="flex items-center justify-between mb-3">
            <h3 class="text-sm font-semibold text-slate-700">Products</h3>
            <button type="button" data-act="addLine"
                    class="px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded text-xs font-medium">
              + Add Product
            </button>
          </div>
          <?php if ($scanEnabled): ?>
          <!-- FR-SKU-02: scan a barcode (or type a SKU) to add a line automatically. -->
          <div class="mb-3">
            <input type="text" id="scan-input" placeholder="🔍 Scan barcode or type SKU, then Enter"
                   data-scan-input
                   class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm font-mono">
            <p id="scan-msg" class="text-xs mt-1 h-4"></p>
          </div>
          <?php endif; ?>
          <div id="line-items" class="space-y-2"></div>
          <p id="no-items" class="text-slate-400 text-sm py-4 text-center border border-dashed border-slate-200 rounded-lg">
            Click "Add Product" to start adding items.
          </p>
        </div>

        <?php if ($taxEnabled): ?>
        <!-- FR-TAX-04: order-level discount, spread across the lines before tax. -->
        <div class="mb-4">
          <label class="block text-xs font-medium text-slate-700 mb-1">Order discount (₦) <span class="text-slate-400 font-normal">- applied across all lines, before tax</span></label>
          <input type="number" name="order_discount" id="order-discount" step="0.01" min="0" value="0"
                 data-input="recalcAll" class="w-40 px-3 py-2 border border-slate-300 rounded-lg text-sm text-right">
        </div>
        <?php endif; ?>

        <!-- Totals -->
        <div class="bg-slate-50 rounded-lg p-4 mb-4 text-sm">
          <?php if ($taxEnabled): ?>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Subtotal:</span><span id="total-subtotal">₦0.00</span></div>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Discount:</span><span id="total-discount" class="text-amber-600">−₦0.00</span></div>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Net (revenue):</span><strong id="total-revenue">₦0.00</strong></div>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Tax:</span><span id="total-tax">₦0.00</span></div>
          <div class="flex justify-between mb-1 pt-1 border-t border-slate-200"><span class="font-semibold">Total due:</span><strong id="total-gross" class="text-slate-900">₦0.00</strong></div>
          <?php if ($canMoney): ?>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Cost of goods:</span><span id="total-cogs" class="text-red-600">₦0.00</span></div>
          <div class="flex justify-between"><span class="font-semibold">Gross Profit:</span><strong id="total-profit" class="text-green-700">₦0.00</strong></div>
          <?php endif; ?>
          <?php else: ?>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Revenue:</span><strong id="total-revenue">₦0.00</strong></div>
          <?php if ($canMoney): ?>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Cost of goods:</span><span id="total-cogs" class="text-red-600">₦0.00</span></div>
          <div class="flex justify-between"><span class="font-semibold">Gross Profit:</span><strong id="total-profit" class="text-green-700">₦0.00</strong></div>
          <?php endif; ?>
          <?php endif; ?>
        </div>

        <button type="button" data-act="showPreview" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg text-sm">
          Record Sale
        </button>
      </form>
    </div>

    <!-- Pre-save confirmation preview (backlog): shows product/qty/price/total/date before the
         sale is actually submitted. No id yet here - that only exists once the sale is saved,
         after which it's shown on the printable receipt. -->
    <div id="preview-modal" style="display:none;background:rgba(15,23,42,.5)" class="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div class="bg-white rounded-2xl p-6 w-full max-w-md shadow-lg border border-slate-200">
        <h3 class="font-bold text-slate-900 mb-1">Confirm this sale</h3>
        <p class="text-xs text-slate-500 mb-4">Review before it's recorded.</p>
        <table class="w-full text-sm mb-3">
          <thead><tr class="text-left text-slate-500 text-xs">
            <th class="pb-1">Product</th><th class="pb-1 text-right">Qty</th><th class="pb-1 text-right">Price</th>
          </tr></thead>
          <tbody id="preview-lines" class="divide-y divide-slate-100"></tbody>
        </table>
        <div class="flex justify-between text-sm font-semibold border-t border-slate-200 pt-2 mb-1">
          <span>Total to pay</span><span id="preview-total">₦0.00</span>
        </div>
        <p class="text-xs text-slate-500 mb-1" id="preview-customer"></p>
        <p class="text-xs text-slate-400 mb-4" id="preview-datetime"></p>
        <label class="flex items-center gap-2 text-xs text-slate-600 mb-4">
          <input type="checkbox" id="preview-hide-again" class="rounded border-slate-300 text-indigo-600">
          Don't show this confirmation again
        </label>
        <div class="flex gap-2">
          <button type="button" data-act="confirmSale" class="flex-1 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Confirm &amp; Record</button>
          <button type="button" data-act="closePreview" class="px-4 py-2 border border-slate-300 rounded-lg text-sm font-semibold text-slate-600 hover:bg-slate-50">Cancel</button>
        </div>
      </div>
    </div>

    <script nonce="<?= csp_nonce() ?>">
    const products = <?= json_encode(array_map(fn($p) => [
      'id'=>$p['id'],'name'=>$p['name'],'unit'=>$p['unit'],
      'selling_price'=>$p['selling_price'],'cost_price'=>$canMoney ? $p['cost_price'] : 0,'quantity'=>$p['quantity']
    ], $allProducts)) ?>;
    const stockMatrix = <?= json_encode((object)$stockMatrix) ?>;   // product id → {location id → on hand}; empty with one location
    const locChoice = <?= $locChoice ? 'true' : 'false' ?>;
    // What a product shows as available: at the chosen location when there is a choice, else the total.
    function availFor(p) {
      if (!locChoice) return p.quantity;
      const loc = document.getElementById('sale-location')?.value;
      const m = stockMatrix[p.id];
      return m && loc in m ? m[loc] : 0;
    }
    function productLabel(p) { return `${p.name} (Avail: ${availFor(p)} ${p.unit})`; }
    const productMap = Object.fromEntries(products.map(p => [p.id, p]));

    // Money is integer kobo end to end. This mirrors Money.php exactly (same half-away-from-zero
    // rounding, applied once per product), so the preview shows what the server will record.
    // Prices in `products` are kobo; text typed in the price fields is naira.
    const K = {
      parse(v) {
        const s = String(v ?? '').replace(/[^0-9.\-]/g, '');
        if (!s || s === '-' || s === '.') return 0;
        const neg = s[0] === '-';
        const [w, f = ''] = s.replace('-', '').split('.');
        const frac = (f + '000').slice(0, 3);
        const k = parseInt(w || '0', 10) * 100 + parseInt(frac.slice(0, 2), 10) + (parseInt(frac[2], 10) >= 5 ? 1 : 0);
        return neg ? -k : k;
      },
      fmt(k) {
        const neg = k < 0; k = Math.abs(k);
        return (neg ? '-' : '') + Math.floor(k / 100).toLocaleString('en-US') + '.' + String(k % 100).padStart(2, '0');
      },
      input(k) { return (k / 100).toFixed(2); },
      scaled(k, n, d) {
        if (!k || !n || !d) return 0;
        const p = BigInt(k) * BigInt(n), s = p < 0n ? -1n : 1n, a = p < 0n ? -p : p;
        return Number(s * ((a * 2n + BigInt(d)) / (2n * BigInt(d))));
      },
      mulQty(k, q) { return K.scaled(k, Math.round(q * 10000), 10000); },
      pct(k, r)    { return K.scaled(k, Math.round(r * 100), 10000); },
      ratio(k, n, d) { return K.scaled(k, Math.round(n * 10000), Math.round(d * 10000)); },
    };
    const vatInclusive = <?= Database::fetchValue('SELECT vat_inclusive FROM tenants WHERE id = ?', [Tenant::id()]) ? 'true' : 'false' ?>;
    const taxEnabled = <?= $taxEnabled ? 'true' : 'false' ?>;
    const taxRates   = <?= json_encode((object)$taxRates) ?>;   // product id → effective %
    const uomEnabled = <?= $uomEnabled ? 'true' : 'false' ?>;
    const uomMap     = <?= json_encode((object)$uomMap) ?>;      // product id → [{id,name,factor}]
    const custEnabled = <?= $custEnabled ? 'true' : 'false' ?>;
    const skipPreview = <?= $skipPreview ? 'true' : 'false' ?>;
    let lineCount = 0;

    // No inline handlers (the CSP forbids them): the markup carries data-act / data-input /
    // data-change / data-idx and these delegated listeners route to the functions below.
    document.addEventListener('click', e => {
      const a = e.target.closest('[data-act]');
      if (!a) return;
      ({
        addLine: () => addLine(),
        showPreview: () => showPreview(),
        confirmSale: () => confirmSale(),
        closePreview: () => closePreview(),
        removeLine: () => { a.closest('.line-item').remove(); recalcAll(); },
      })[a.dataset.act]?.();
    });
    document.addEventListener('input', e => {
      const t = e.target.closest('[data-input]');
      if (!t) return;
      if (t.dataset.input === 'recalcLine') recalcLine(Number(t.dataset.idx));
      else if (t.dataset.input === 'recalcAll') recalcAll();
    });
    document.addEventListener('change', e => {
      const t = e.target.closest('[data-change]');
      if (!t) return;
      if (t.dataset.change === 'locationChanged') {
        // Availability follows the location: relabel every product dropdown already on the page.
        document.querySelectorAll('.line-item select[name$="[product_id]"]').forEach(sel => {
          [...sel.options].forEach(o => { const p = productMap[o.value]; if (p) o.textContent = productLabel(p); });
        });
      }
      else if (t.dataset.change === 'productChanged') productChanged(t, Number(t.dataset.idx));
      else if (t.dataset.change === 'uomChanged') uomChanged(Number(t.dataset.idx));
    });
    document.addEventListener('keydown', e => {
      const t = e.target.closest('[data-scan-input]');
      if (t && e.key === 'Enter') { e.preventDefault(); scanAdd(t); }
    });

    function addLine() {
      document.getElementById('no-items').style.display = 'none';
      const idx = lineCount++;
      const div = document.createElement('div');
      div.className = 'flex gap-2 items-start line-item border border-slate-200 rounded-lg p-3';
      div.innerHTML = `
        <div class="flex-1">
          <select name="items[${idx}][product_id]" data-change="productChanged" data-idx="${idx}"
                  class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm mb-1">
            <option value="">- Select product -</option>
            ${products.map(p => `<option value="${p.id}" data-idx="${idx}">${productLabel(p)}</option>`).join('')}
          </select>
          ${uomEnabled ? `<select name="items[${idx}][uom_id]" id="uom-${idx}" data-change="uomChanged" data-idx="${idx}"
                  class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm mb-1 bg-white" style="display:none"></select>` : ''}
          <div class="flex gap-2">
            <div class="flex-1">
              <label class="text-xs text-slate-500">Qty</label>
              <input type="number" name="items[${idx}][quantity]" step="0.0001" min="0.0001"
                     id="qty-${idx}" data-input="recalcLine" data-idx="${idx}"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </div>
            <div class="flex-1">
              <label class="text-xs text-slate-500">Unit Price (₦)</label>
              <input type="number" name="items[${idx}][unit_price]" step="0.01" min="0"
                     id="price-${idx}" data-input="recalcLine" data-idx="${idx}"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </div>
            ${taxEnabled ? `
            <div class="flex-1">
              <label class="text-xs text-slate-500">Discount (₦)</label>
              <input type="number" name="items[${idx}][discount]" step="0.01" min="0" value="0"
                     id="disc-${idx}" data-input="recalcLine" data-idx="${idx}"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </div>` : ''}
            <div class="flex-1">
              <label class="text-xs text-slate-500">Line Total</label>
              <input type="text" readonly id="line-total-${idx}"
                     class="w-full px-2 py-1 bg-slate-50 border border-slate-200 rounded text-sm">
            </div>
          </div>
        </div>
        <button type="button" data-act="removeLine"
                class="mt-1 text-red-400 hover:text-red-600 p-1">✕</button>
      `;
      document.getElementById('line-items').appendChild(div);
    }

    function productChanged(sel, idx) {
      const p = productMap[sel.value];
      // Rebuild the unit dropdown for this product (base unit + any alternates).
      if (uomEnabled) {
        const usel = document.getElementById(`uom-${idx}`);
        if (usel) {
          const alts = uomMap[sel.value] || [];
          if (p) {
            usel.innerHTML = `<option value="">${p.unit} (base)</option>` +
              alts.map(u => `<option value="${u.id}" data-factor="${u.factor}">${u.name} (×${u.factor})</option>`).join('');
            usel.style.display = alts.length ? '' : 'none';
            usel.value = '';
          }
        }
      }
      if (p) {
        document.getElementById(`price-${idx}`).value = K.input(p.selling_price);
        recalcLine(idx);
      }
    }

    // Default the unit price to the base price × the chosen pack factor (still editable).
    function uomChanged(idx) {
      const usel = document.getElementById(`uom-${idx}`);
      const psel = document.querySelector(`[name="items[${idx}][product_id]"]`);
      const p = productMap[psel?.value];
      if (!p) return;
      const opt = usel.options[usel.selectedIndex];
      const factor = parseFloat(opt?.dataset?.factor) || 1;
      document.getElementById(`price-${idx}`).value = K.input(K.mulQty(p.selling_price, factor));
      recalcLine(idx);
    }

    // The base-unit multiplier currently selected on a line (1 when no alternate unit).
    function lineFactor(div) {
      const usel = div.querySelector('[name$="[uom_id]"]');
      if (!usel || !usel.value) return 1;
      const opt = usel.options[usel.selectedIndex];
      return parseFloat(opt?.dataset?.factor) || 1;
    }

    <?php if ($scanEnabled): ?>
    // FR-SKU-02: resolve a scanned code and drop in a pre-filled line.
    async function scanAdd(input) {
      const code = input.value.trim();
      const msg  = document.getElementById('scan-msg');
      if (!code) return;
      try {
        const res = await fetch(`?ajax=scan&code=${encodeURIComponent(code)}`);
        const data = await res.json();
        if (data.error) { msg.className = 'text-xs mt-1 h-4 text-red-600'; msg.textContent = data.error; }
        else {
          addLine();
          const idx = lineCount - 1;
          const psel = document.querySelector(`[name="items[${idx}][product_id]"]`);
          psel.value = data.product_id; productChanged(psel, idx);
          if (data.uom_id) { const u = document.getElementById(`uom-${idx}`); if (u) { u.value = data.uom_id; uomChanged(idx); } }
          document.getElementById(`qty-${idx}`).value = 1; recalcLine(idx);
          const p = productMap[String(data.product_id)];
          msg.className = 'text-xs mt-1 h-4 text-green-600'; msg.textContent = (p ? p.name : 'Product') + ' added.';
        }
      } catch (e) { msg.className = 'text-xs mt-1 h-4 text-red-600'; msg.textContent = 'Scan failed.'; }
      input.value = ''; input.focus();
    }
    <?php endif; ?>

    function recalcLine(idx) {
      const qty   = parseFloat(document.getElementById(`qty-${idx}`)?.value) || 0;
      const price = K.parse(document.getElementById(`price-${idx}`)?.value);
      const disc  = K.parse(document.getElementById(`disc-${idx}`)?.value);
      const net   = Math.max(K.mulQty(price, qty) - disc, 0);
      const el = document.getElementById(`line-total-${idx}`);
      if (el) el.value = '₦' + K.fmt(net);
      recalcAll();
    }

    // Mirrors SaleModel::create - line discount, then the order discount pro-rata, then tax.
    // All kobo; the last line takes the order-discount rounding remainder, as on the server.
    function recalcAll() {
      const lines = [];
      document.querySelectorAll('.line-item').forEach(div => {
        const sel   = div.querySelector('select');
        const p     = productMap[sel?.value];
        const qty   = parseFloat(div.querySelector('[name$="[quantity]"]')?.value) || 0;
        const price = K.parse(div.querySelector('[name$="[unit_price]"]')?.value);
        const disc  = K.parse(div.querySelector('[name$="[discount]"]')?.value);
        const list  = K.mulQty(price, qty);
        const factor = uomEnabled ? lineFactor(div) : 1;   // COGS is per BASE unit
        const baseQty = Math.round(qty * factor * 10000) / 10000;
        lines.push({
          list,
          discount: Math.min(Math.max(disc, 0), list),
          cogs: p ? K.mulQty(p.cost_price, baseQty) : 0,
          rate: (taxEnabled && p) ? (parseFloat(taxRates[p.id]) || 0) : 0,
        });
      });

      const subtotal  = lines.reduce((s, l) => s + l.list, 0);
      const afterLine = lines.reduce((s, l) => s + (l.list - l.discount), 0);
      let orderDisc   = K.parse(document.getElementById('order-discount')?.value);
      orderDisc = Math.min(Math.max(orderDisc, 0), afterLine);

      // Same method as the server: split by remainder, then VAT.
      const split = (total, weights) => {
        const sum = weights.reduce((a, b) => a + b, 0);
        if (sum <= 0 || total === 0) return weights.map(() => 0);
        const T = BigInt(total), S = BigInt(sum), parts = [], rem = []; let given = 0n;
        weights.forEach((w, i) => { const ex = T * BigInt(w); parts.push(ex / S); rem.push([ex % S, i]); given += ex / S; });
        let left = Number(T - given);
        rem.sort((a, b) => (a[0] === b[0] ? 0 : (a[0] > b[0] ? -1 : 1)) || (a[1] - b[1]));
        for (const [, i] of rem) { if (left <= 0) break; parts[i] += 1n; left--; }
        return parts.map(Number);
      };
      const shares = split(orderDisc, lines.map(l => l.list - l.discount));
      let revenue = 0, tax = 0, cogs = 0, discount = 0;
      lines.forEach((l, i) => {
        const amount = l.list - l.discount - shares[i];
        const bp = Math.round(l.rate * 100);
        const lineTax = vatInclusive ? (bp > 0 ? K.scaled(amount, bp, 10000 + bp) : 0) : K.pct(amount, l.rate);
        revenue  += vatInclusive ? amount - lineTax : amount;
        tax      += lineTax;
        cogs     += l.cogs;
        discount += l.discount + shares[i];
      });

      const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
      set('total-subtotal', '₦' + K.fmt(subtotal));
      set('total-discount', '−₦' + K.fmt(discount));
      set('total-revenue',  '₦' + K.fmt(revenue));
      set('total-tax',      '₦' + K.fmt(tax));
      set('total-gross',    '₦' + K.fmt(revenue + tax));
      set('total-cogs',     '₦' + K.fmt(cogs));
      set('total-profit',   '₦' + K.fmt(revenue - cogs));
    }

    // Pre-save confirmation preview (backlog): built entirely from what's already on the page -
    // no extra request needed. Only "Confirm" inside the modal actually submits the form.
    function showPreview() {
      const form = document.getElementById('sale-form');
      if (!form.reportValidity()) return; // form.submit() below would skip HTML5 validation
      if (skipPreview) { form.requestSubmit(); return; }

      const rows = [];
      document.querySelectorAll('.line-item').forEach(div => {
        const sel = div.querySelector('select');
        const p   = productMap[sel?.value];
        if (!p) return;
        const qty   = div.querySelector('[name$="[quantity]"]')?.value || '0';
        const price = K.parse(div.querySelector('[name$="[unit_price]"]')?.value);
        rows.push({ name: p.name, qty, price });
      });
      if (!rows.length) { window.imsNotice('Add at least one product first.'); return; }

      document.getElementById('preview-lines').innerHTML = rows.map(r =>
        `<tr><td class="py-1">${r.name}</td><td class="py-1 text-right">${r.qty}</td><td class="py-1 text-right">₦${K.fmt(r.price)}</td></tr>`
      ).join('');

      const totalEl = taxEnabled ? document.getElementById('total-gross') : document.getElementById('total-revenue');
      document.getElementById('preview-total').textContent = totalEl ? totalEl.textContent : '₦0.00';

      const custSel = custEnabled ? document.querySelector('[name="customer_id"]') : null;
      const custText = custSel && custSel.value ? custSel.options[custSel.selectedIndex].text : '';
      document.getElementById('preview-customer').textContent = custText ? `Customer: ${custText}` : '';

      const saleDate = document.querySelector('[name="sale_date"]')?.value || '';
      document.getElementById('preview-datetime').textContent = `${saleDate}, ${new Date().toLocaleTimeString()}`;

      document.getElementById('preview-modal').style.display = 'flex';
    }

    function closePreview() {
      document.getElementById('preview-modal').style.display = 'none';
    }

    function confirmSale() {
      document.getElementById('hide-preview-again').value =
        document.getElementById('preview-hide-again').checked ? '1' : '';
      document.getElementById('preview-modal').style.display = 'none';
      document.getElementById('sale-form').requestSubmit();
    }
    </script>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'New Sale', 'content' => $content]);
    exit;
}

// Detail view
if ($action === 'view' && isset($_GET['id'])) {
    $saleId = Sanitize::int($_GET['id']);
    $sale   = SaleModel::find($saleId);
    if (!$sale) {
        http_response_code(404);
        require VIEW_PATH . '/errors/404.php';
        exit;
    }
    $items   = SaleModel::items($saleId);
    $summary = SaleModel::summary($saleId);

    ob_start(); ?>
    <div>
    <div class="flex items-center justify-between mb-4">
      <?php if (($_GET['back'] ?? '') === 'financial'):
        $bq = array_filter(['daily' => Sanitize::date($_GET['daily'] ?? ''), 'from' => Sanitize::date($_GET['from'] ?? ''), 'to' => Sanitize::date($_GET['to'] ?? '')]); ?>
      <a href="<?= BASE_URL ?>/financial.php?<?= e(http_build_query($bq)) ?>#daily-summary" class="text-sm text-blue-600 hover:underline inline-block">← Back to Daily Summary</a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>/sales.php" class="text-sm text-blue-600 hover:underline inline-block">← Back to Sales</a>
      <?php endif; ?>
      <a href="<?= BASE_URL ?>/sales.php?action=receipt&id=<?= $sale['id'] ?>" target="_blank"
         class="text-sm text-blue-600 hover:underline inline-block">Print receipt</a>
    </div>
    <div class="max-w-2xl bg-white rounded-xl border border-slate-100 shadow-sm p-6">
      <div class="flex items-start justify-between mb-6">
        <div>
          <h2 class="text-lg font-bold text-slate-900">Sale #<?= $sale['id'] ?><?= $sale['customer_name'] ? ' · ' . e($sale['customer_name']) : '' ?></h2>
          <p class="text-sm text-slate-500">
            <?= $sale['sale_date'] ?> · <?= $sale['created_at'] ?>
            <?php if ($sale['created_by_username']): ?>· recorded by <?= e($sale['created_by_username']) ?><?php endif; ?>
          </p>
          <?php
          if (!empty($sale['customer_id']) && Tier::feature('customers')):
              $saleCustomer = CustomerModel::find((int)$sale['customer_id']);
              $saleInvoice  = Database::fetchOne('SELECT id, invoice_number FROM invoices WHERE sale_id = ? AND tenant_id = ?', [$sale['id'], Tenant::id()]);
          ?>
          <p class="text-sm text-slate-600 mt-1">
            <?php if ($saleCustomer): ?><a href="<?= BASE_URL ?>/customers.php?action=view&id=<?= $saleCustomer['id'] ?>" class="text-indigo-600 hover:underline"><?= e($saleCustomer['name']) ?></a><?php endif; ?>
            <span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= ($sale['payment_type'] ?? 'cash') === 'credit' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-600' ?>"><?= ($sale['payment_type'] ?? 'cash') === 'credit' ? 'Credit' : 'Cash' ?></span>
            <?php if ($saleInvoice): ?>· <a href="<?= BASE_URL ?>/invoices.php?action=view&id=<?= $saleInvoice['id'] ?>" class="text-indigo-600 hover:underline font-mono"><?= e($saleInvoice['invoice_number']) ?></a><?php endif; ?>
          </p>
          <?php endif; ?>
        </div>
        <span class="px-3 py-1 rounded-full text-xs font-medium <?= $sale['status']==='completed' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700' ?>">
          <?= ucfirst($sale['status']) ?>
        </span>
      </div>
      <table class="w-full text-sm mb-6">
        <thead class="bg-slate-50 border-b">
          <tr>
            <th class="text-left px-3 py-2 font-medium text-slate-600">Product</th>
            <th class="text-right px-3 py-2 font-medium text-slate-600">Qty</th>
            <th class="text-right px-3 py-2 font-medium text-slate-600">Unit Price</th>
            <th class="text-right px-3 py-2 font-medium text-slate-600">Revenue</th>
            <?php if ($canMoney): ?><th class="text-right px-3 py-2 font-medium text-slate-600">Cost</th>
            <th class="text-right px-3 py-2 font-medium text-slate-600">Gross Profit</th><?php endif; ?>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($items as $item): ?>
          <tr>
            <td class="px-3 py-2"><?= e($item['product_name']) ?> <span class="text-slate-400 text-xs"><?= e($item['unit']) ?></span></td>
            <td class="px-3 py-2 text-right font-mono">
              <?php if (!empty($item['uom_id']) && $item['uom_quantity'] !== null): ?>
                <?= fmt_qty($item['uom_quantity']) ?>
                <span class="text-xs text-slate-400">× <?= rtrim(rtrim(number_format((float)$item['uom_factor'],2),'0'),'.') ?> = <?= fmt_qty($item['quantity']) ?></span>
              <?php else: ?><?= fmt_qty($item['quantity']) ?><?php endif; ?>
            </td>
            <td class="px-3 py-2 text-right"><?= money($item['unit_price']) ?></td>
            <td class="px-3 py-2 text-right"><?= money($item['line_revenue']) ?></td>
            <?php if ($canMoney): ?><td class="px-3 py-2 text-right text-red-600"><?= money($item['line_cogs']) ?></td>
            <td class="px-3 py-2 text-right text-green-700 font-medium"><?= money($item['line_gross_profit']) ?></td><?php endif; ?>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot class="border-t border-slate-200 font-semibold bg-slate-50">
          <tr>
            <td colspan="3" class="px-3 py-2"><?= (float)($sale['tax_total'] ?? 0) > 0 || (float)($sale['discount_total'] ?? 0) > 0 ? 'Net of tax' : 'Totals' ?></td>
            <td class="px-3 py-2 text-right"><?= money($sale['revenue']) ?></td>
            <?php if ($canMoney): ?><td class="px-3 py-2 text-right text-red-600"><?= money($sale['cogs']) ?></td>
            <td class="px-3 py-2 text-right text-green-700"><?= money($sale['gross_profit']) ?></td><?php endif; ?>
          </tr>
          <?php if ((float)($sale['discount_total'] ?? 0) > 0): ?>
          <tr class="font-normal text-amber-700"><td colspan="3" class="px-3 py-1">Discount given</td><td class="px-3 py-1 text-right">−<?= money($sale['discount_total']) ?></td><?php if ($canMoney): ?><td colspan="2"></td><?php endif; ?></tr>
          <?php endif; ?>
          <?php if ((float)($sale['tax_total'] ?? 0) > 0): ?>
          <tr class="font-normal"><td colspan="3" class="px-3 py-1 text-slate-600">Tax</td><td class="px-3 py-1 text-right"><?= money($sale['tax_total']) ?></td><?php if ($canMoney): ?><td colspan="2"></td><?php endif; ?></tr>
          <tr class="border-t border-slate-200"><td colspan="3" class="px-3 py-2">Total charged</td><td class="px-3 py-2 text-right"><?= money($sale['gross_total']) ?></td><?php if ($canMoney): ?><td colspan="2"></td><?php endif; ?></tr>
          <?php endif; ?>
        </tfoot>
      </table>
      <?php if ($sale['status'] === 'completed' && $sale['sale_date'] === \Ims\Modules\Day\Day::businessDate(Tenant::id(), date('Y-m-d')) && !\Ims\Modules\Returns\Returns::hasReturns(Tenant::id(), (int)$sale['id'])): ?>
      <form method="POST" data-confirm="Void this sale? Inventory will be restored." class="mb-6">
        <?= CSRF::field() ?>
        <input type="hidden" name="action" value="void">
        <input type="hidden" name="sale_id" value="<?= $sale['id'] ?>">
        <button type="submit" class="px-4 py-2 bg-red-100 hover:bg-red-200 text-red-700 rounded-lg text-sm font-medium">
          Void Sale
        </button>
      </form>
      <?php endif; ?>

      <!-- Sale summary (backlog): line items grouped by category, and a note you can add to any
           time after the sale. Always visible here, not just in the one-time confirmation modal. -->
      <div class="pt-5 border-t border-slate-100">
        <h3 class="text-sm font-semibold text-slate-700 mb-2">Summary</h3>
        <?php if ($summary): ?>
        <ul class="text-sm text-slate-600 space-y-1 mb-4">
          <?php foreach ($summary as $g): ?>
          <li><?= e($g['category']) ?> (<?= e(implode(', ', $g['products'])) ?>)</li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <?php if (!empty($sale['notes'])): ?>
        <div class="mb-3">
          <p class="text-xs font-medium text-slate-500 mb-1">Notes</p>
          <p class="text-sm text-slate-700 whitespace-pre-line bg-slate-50 rounded-lg p-3 border border-slate-100"><?= e($sale['notes']) ?></p>
        </div>
        <?php endif; ?>

        <form method="POST" class="flex gap-2 items-start">
          <?= CSRF::field() ?>
          <input type="hidden" name="action" value="save_note">
          <input type="hidden" name="sale_id" value="<?= $sale['id'] ?>">
          <textarea name="note" rows="2" maxlength="500" placeholder="Add a note..."
                    class="flex-1 px-3 py-2 border border-slate-300 rounded-lg text-sm"></textarea>
          <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-medium whitespace-nowrap">
            Add note
          </button>
        </form>
      </div>
    </div>
    </div>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Sale Details', 'content' => $content]);
    exit;
}

// Printable receipt (backlog): a customer-facing document, shown right after confirming a sale
// and reachable again any time later from the sale detail page. Mirrors invoice_print.php's
// standalone/print-friendly pattern - not run through the app shell. Every tier records sales,
// so this is not Enterprise-gated like invoices are; just needs an authenticated user.
if ($action === 'receipt' && isset($_GET['id'])) {
    $saleId = Sanitize::int($_GET['id']);
    $sale   = SaleModel::find($saleId);
    if (!$sale) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }
    $items    = SaleModel::items($saleId);
    $business = Database::fetchValue('SELECT business_name FROM tenants WHERE id = ?', [Tenant::id()]) ?: 'BIZLQ';
    ?><!doctype html>
    <html lang="en">
    <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sale #<?= $sale['id'] ?> - <?= e($business) ?></title>
    <style>
      body{margin:0;background:#f8fafc}
      .toolbar{max-width:680px;margin:16px auto;display:flex;gap:8px;justify-content:flex-end;padding:0 24px}
      .btn{padding:8px 16px;border-radius:8px;font-size:13px;font-weight:600;border:0;cursor:pointer;text-decoration:none;display:inline-block}
      .btn-print{background:#4338ca;color:#fff}
      .btn-back{background:#e2e8f0;color:#334155}
      .sheet{background:#fff;max-width:680px;margin:0 auto;box-shadow:0 1px 3px rgba(0,0,0,.1);border-radius:8px;font-family:Arial,Helvetica,sans-serif;color:#0f172a;padding:24px}
      @media print{.toolbar{display:none}body{background:#fff}.sheet{box-shadow:none}}
    </style>
    <script src="<?= BASE_URL ?>/assets/js/ui.js" defer></script>
    </head>
    <body>
      <div class="toolbar">
        <a href="<?= BASE_URL ?>/sales.php?action=view&id=<?= $sale['id'] ?>" class="btn btn-back">← Back</a>
        <button data-print class="btn btn-print">Print / Save PDF</button>
      </div>
      <div class="sheet">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #e2e8f0;padding-bottom:16px;margin-bottom:20px">
          <div>
            <div style="font-size:20px;font-weight:bold;color:#4338ca"><?= e($business) ?></div>
            <div style="font-size:12px;color:#64748b;margin-top:4px">Sale receipt</div>
          </div>
          <div style="text-align:right">
            <div style="font-size:22px;font-weight:bold;letter-spacing:1px;color:#0f172a">RECEIPT</div>
            <div style="font-size:13px;color:#334155;margin-top:2px">Sale #<?= $sale['id'] ?></div>
          </div>
        </div>

        <div style="display:flex;justify-content:space-between;margin-bottom:20px;font-size:13px">
          <?php if (Tier::feature('customers') && $sale['customer_name']): ?>
          <div>
            <div style="color:#94a3b8;font-size:11px;text-transform:uppercase;margin-bottom:4px">Customer</div>
            <div style="font-weight:bold"><?= e($sale['customer_name']) ?></div>
            <div style="color:#475569;text-transform:capitalize"><?= e($sale['payment_type'] ?? 'cash') ?></div>
          </div>
          <?php endif; ?>
          <div style="text-align:right;color:#475569;margin-left:auto">
            <div>Date: <strong><?= e($sale['sale_date']) ?></strong></div>
            <div>Time: <strong><?= e(date('H:i', strtotime($sale['created_at']))) ?></strong></div>
          </div>
        </div>

        <table style="width:100%;border-collapse:collapse;font-size:13px;margin-bottom:20px">
          <thead>
            <tr style="background:#f1f5f9;text-align:left">
              <th style="padding:8px 10px">Item</th>
              <th style="padding:8px 10px;text-align:right">Qty</th>
              <th style="padding:8px 10px;text-align:right">Unit price</th>
              <th style="padding:8px 10px;text-align:right">Amount</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($items as $l): ?>
            <tr style="border-bottom:1px solid #e2e8f0">
              <td style="padding:8px 10px"><?= e($l['product_name']) ?></td>
              <td style="padding:8px 10px;text-align:right"><?= fmt_qty((float)$l['quantity']) ?></td>
              <td style="padding:8px 10px;text-align:right"><?= money($l['unit_price']) ?></td>
              <td style="padding:8px 10px;text-align:right"><?= money($l['line_revenue']) ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>

        <div style="margin-left:auto;width:260px;font-size:13px">
          <?php if ((float)($sale['discount_total'] ?? 0) > 0): ?>
          <div style="display:flex;justify-content:space-between;padding:4px 0"><span style="color:#64748b">Discount</span><span style="color:#b45309">−<?= money($sale['discount_total']) ?></span></div>
          <?php endif; ?>
          <?php if (Tier::feature('tax') && (float)($sale['tax_total'] ?? 0) > 0): ?>
          <div style="display:flex;justify-content:space-between;padding:4px 0"><span style="color:#64748b">Net</span><span><?= money($sale['revenue']) ?></span></div>
          <div style="display:flex;justify-content:space-between;padding:4px 0"><span style="color:#64748b">Tax</span><span><?= money($sale['tax_total']) ?></span></div>
          <div style="display:flex;justify-content:space-between;padding:8px 0;border-top:1px solid #e2e8f0;font-weight:bold">
            <span>Total paid</span><span><?= money($sale['gross_total']) ?></span>
          </div>
          <?php else: ?>
          <div style="display:flex;justify-content:space-between;padding:8px 0;border-top:1px solid #e2e8f0;font-weight:bold">
            <span>Total paid</span><span><?= money($sale['revenue']) ?></span>
          </div>
          <?php endif; ?>
        </div>

        <p style="font-size:11px;color:#94a3b8;margin-top:28px;border-top:1px solid #e2e8f0;padding-top:12px">Thank you for your business.</p>
      </div>
    </body>
    </html>
    <?php
    exit;
}

// List
$page    = max(1,(int)($_GET['page']??1));
$filters = [
    'from'   => Sanitize::date($_GET['from'] ?? '') ?? '',
    'to'     => Sanitize::date($_GET['to']   ?? '') ?? '',
    'status' => $_GET['status'] ?? '',
];
$result  = SaleModel::all($filters, $page);
$sales   = $result['data'];
$pg      = $result['pagination'];
$baseUrl = BASE_URL . '/sales.php?' . http_build_query(array_filter($filters));

ob_start(); ?>
<div class="flex flex-wrap gap-3 mb-5 items-start">
  <form class="flex flex-wrap gap-2" method="GET">
    <input type="date" name="from" value="<?= $filters['from'] ?>"
           class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <input type="date" name="to" value="<?= $filters['to'] ?>"
           class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <select name="status" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
      <option value="">All Statuses</option>
      <option value="completed" <?= $filters['status']==='completed'?'selected':''?>>Completed</option>
      <option value="cancelled" <?= $filters['status']==='cancelled'?'selected':''?>>Cancelled</option>
    </select>
    <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 rounded-lg text-sm">Filter</button>
  </form>
  <?php if ($dayOpen): ?>
  <a href="?action=new" class="ml-auto px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium">
    + New Sale
  </a>
  <?php else: ?>
  <button type="button" disabled
          title="No active business day. Open the day from the dashboard before recording sales."
          class="ml-auto px-4 py-2 bg-slate-200 text-slate-400 rounded-lg text-sm font-medium cursor-not-allowed">
    Day Not Open
  </button>
  <?php endif; ?>
</div>

<div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Sale #</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Customer</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Recorded by</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Revenue</th>
          <?php if ($canMoney): ?><th class="text-right px-4 py-3 font-medium text-slate-600">Cost</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Gross Profit</th><?php endif; ?>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($sales)): ?>
        <tr><td colspan="<?= $canMoney ? 9 : 7 ?>" class="px-4 py-10 text-center text-slate-400">No sales found.</td></tr>
        <?php else: foreach ($sales as $s): ?>
        <tr class="hover:bg-slate-50 <?= $s['status']==='cancelled'?'opacity-60':'' ?>">
          <td class="px-4 py-3 font-mono font-medium">#<?= $s['id'] ?></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['sale_date'] ?></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['customer_name'] ? e($s['customer_name']) : '<span class="text-slate-300">Walk-in</span>' ?></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['created_by_username'] ? e($s['created_by_username']) : '<span class="text-slate-300">-</span>' ?></td>
          <td class="px-4 py-3 text-right font-medium"><?= money($s['revenue']) ?></td>
          <?php if ($canMoney): ?><td class="px-4 py-3 text-right text-red-600"><?= money($s['cogs']) ?></td>
          <td class="px-4 py-3 text-right text-green-700 font-medium"><?= money($s['gross_profit']) ?></td><?php endif; ?>
          <td class="px-4 py-3">
            <span class="px-2 py-0.5 rounded text-xs font-medium
              <?= $s['status']==='completed' ? 'bg-green-100 text-green-700' : 'bg-red-100 text-red-700' ?>">
              <?= ucfirst($s['status']) ?>
            </span>
          </td>
          <td class="px-4 py-3 text-right">
            <a href="?action=view&id=<?= $s['id'] ?>"
               class="inline-block px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded-lg text-xs font-medium">
              View
            </a>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pg['totalPages'] > 1): ?>
  <div class="px-4 py-3 border-t"><?= paginationHtml($pg, $baseUrl) ?></div>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Sales', 'content' => $content]);
