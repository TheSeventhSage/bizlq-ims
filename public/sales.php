<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// FR-RECON-10: in continuous mode (Enterprise) sales are never gated on an open day; in daily mode
// (SMB default) they are. $dayOpen drives whether recording is allowed and the UI copy.
$dayOpen = ReconPolicy::salesAllowed();

// AJAX: get product details
if (isset($_GET['ajax']) && $_GET['ajax'] === 'product' && isset($_GET['pid'])) {
    $p = ProductModel::find((int)$_GET['pid']);
    jsonResponse($p ? [
        'id'            => $p['id'],
        'name'          => $p['name'],
        'unit'          => $p['unit'],
        'selling_price' => $p['selling_price'],
        'cost_price'    => $p['cost_price'],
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
                'unit_price' => Sanitize::decimal($item['unit_price']),
                // FR-TAX-04: line discount. Ignored unless the tax/discount feature is on.
                'discount'   => Tier::feature('tax') ? Sanitize::decimal($item['discount'] ?? 0) : 0,
                // FR-UOM-01: the unit the qty/price were entered in. Ignored unless UoM is on.
                'uom_id'     => Tier::feature('uom') ? (((int)($item['uom_id'] ?? 0)) ?: null) : null,
            ];
        }
        // FR-CUST-02/03: Enterprise tenants may attribute the sale to a customer and mark it
        // a credit sale (raising a receivable). Ignored entirely for SMB (opts stays empty).
        $opts = [];
        if (Tier::feature('customers') && !empty($_POST['customer_id'])) {
            $opts['customer_id'] = Sanitize::int($_POST['customer_id']);
            $opts['credit']      = ($_POST['payment_type'] ?? 'cash') === 'credit';
            $opts['due_date']    = Sanitize::date($_POST['due_date'] ?? '') ?: null;
        }
        if (Tier::feature('tax') && !empty($_POST['order_discount'])) {
            $opts['order_discount'] = Sanitize::decimal($_POST['order_discount']);
        }
        if (empty($items)) {
            Flash::error('Add at least one product to the sale.');
        } else {
            $result = SaleModel::create($date, $items, $notes, $opts);
            if ($result['success']) {
                $msg = "Sale #{$result['sale_id']} recorded successfully.";
                if (!empty($result['invoice_id'])) $msg .= ' Invoice raised.';
                Flash::success($msg);
                redirect('sales.php');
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
        foreach ($allProducts as $p) $taxRates[$p['id']] = TaxModel::rateForProduct((int)$p['id']);
    }
    // FR-UOM-01 / FR-SKU-02: per-product alternate units + whether scanning is available.
    $uomEnabled  = Tier::feature('uom');
    $scanEnabled = Tier::feature('barcodes');
    $uomMap      = [];
    if ($uomEnabled) {
        foreach ($allProducts as $p) {
            $rows = UomModel::forProduct((int)$p['id']);
            if ($rows) $uomMap[$p['id']] = array_map(fn($u) => ['id'=>(int)$u['id'],'name'=>$u['name'],'factor'=>(float)$u['factor']], $rows);
        }
    }
    ob_start(); ?>
    <a href="<?= BASE_URL ?>/sales.php" class="text-sm text-blue-600 hover:underline mb-4 inline-block">← Back to Sales</a>
    <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6 max-w-3xl">
      <form method="POST" id="sale-form">
        <?= CSRF::field() ?>
        <input type="hidden" name="action" value="create_sale">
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
        </div>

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
            <button type="button" onclick="addLine()"
                    class="px-3 py-1.5 bg-blue-50 hover:bg-blue-100 text-blue-700 rounded text-xs font-medium">
              + Add Product
            </button>
          </div>
          <?php if ($scanEnabled): ?>
          <!-- FR-SKU-02: scan a barcode (or type a SKU) to add a line automatically. -->
          <div class="mb-3">
            <input type="text" id="scan-input" placeholder="🔍 Scan barcode or type SKU, then Enter"
                   onkeydown="if(event.key==='Enter'){event.preventDefault();scanAdd(this);}"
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
                 oninput="recalcAll()" class="w-40 px-3 py-2 border border-slate-300 rounded-lg text-sm text-right">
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
          <div class="flex justify-between mb-1"><span class="text-slate-600">Cost of goods:</span><span id="total-cogs" class="text-red-600">₦0.00</span></div>
          <div class="flex justify-between"><span class="font-semibold">Gross Profit:</span><strong id="total-profit" class="text-green-700">₦0.00</strong></div>
          <?php else: ?>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Revenue:</span><strong id="total-revenue">₦0.00</strong></div>
          <div class="flex justify-between mb-1"><span class="text-slate-600">Cost of goods:</span><span id="total-cogs" class="text-red-600">₦0.00</span></div>
          <div class="flex justify-between"><span class="font-semibold">Gross Profit:</span><strong id="total-profit" class="text-green-700">₦0.00</strong></div>
          <?php endif; ?>
        </div>

        <button type="submit" class="px-5 py-2 bg-blue-600 hover:bg-blue-700 text-white font-medium rounded-lg text-sm">
          Record Sale
        </button>
      </form>
    </div>

    <script>
    const products = <?= json_encode(array_map(fn($p) => [
      'id'=>$p['id'],'name'=>$p['name'],'unit'=>$p['unit'],
      'selling_price'=>$p['selling_price'],'cost_price'=>$p['cost_price'],'quantity'=>$p['quantity']
    ], $allProducts)) ?>;
    const productMap = Object.fromEntries(products.map(p => [p.id, p]));
    const taxEnabled = <?= $taxEnabled ? 'true' : 'false' ?>;
    const taxRates   = <?= json_encode((object)$taxRates) ?>;   // product id → effective %
    const uomEnabled = <?= $uomEnabled ? 'true' : 'false' ?>;
    const uomMap     = <?= json_encode((object)$uomMap) ?>;      // product id → [{id,name,factor}]
    let lineCount = 0;

    function addLine() {
      document.getElementById('no-items').style.display = 'none';
      const idx = lineCount++;
      const div = document.createElement('div');
      div.className = 'flex gap-2 items-start line-item border border-slate-200 rounded-lg p-3';
      div.innerHTML = `
        <div class="flex-1">
          <select name="items[${idx}][product_id]" onchange="productChanged(this,${idx})"
                  class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm mb-1">
            <option value="">- Select product -</option>
            ${products.map(p => `<option value="${p.id}" data-idx="${idx}">${p.name} (Avail: ${p.quantity} ${p.unit})</option>`).join('')}
          </select>
          ${uomEnabled ? `<select name="items[${idx}][uom_id]" id="uom-${idx}" onchange="uomChanged(${idx})"
                  class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm mb-1 bg-white" style="display:none"></select>` : ''}
          <div class="flex gap-2">
            <div class="flex-1">
              <label class="text-xs text-slate-500">Qty</label>
              <input type="number" name="items[${idx}][quantity]" step="0.01" min="0.01"
                     id="qty-${idx}" oninput="recalcLine(${idx})"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </div>
            <div class="flex-1">
              <label class="text-xs text-slate-500">Unit Price (₦)</label>
              <input type="number" name="items[${idx}][unit_price]" step="0.01" min="0"
                     id="price-${idx}" oninput="recalcLine(${idx})"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </div>
            ${taxEnabled ? `
            <div class="flex-1">
              <label class="text-xs text-slate-500">Discount (₦)</label>
              <input type="number" name="items[${idx}][discount]" step="0.01" min="0" value="0"
                     id="disc-${idx}" oninput="recalcLine(${idx})"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </div>` : ''}
            <div class="flex-1">
              <label class="text-xs text-slate-500">Line Total</label>
              <input type="text" readonly id="line-total-${idx}"
                     class="w-full px-2 py-1 bg-slate-50 border border-slate-200 rounded text-sm">
            </div>
          </div>
        </div>
        <button type="button" onclick="this.closest('.line-item').remove(); recalcAll()"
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
        document.getElementById(`price-${idx}`).value = p.selling_price;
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
      document.getElementById(`price-${idx}`).value = (p.selling_price * factor).toFixed(2);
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
      const price = parseFloat(document.getElementById(`price-${idx}`)?.value) || 0;
      const disc  = parseFloat(document.getElementById(`disc-${idx}`)?.value) || 0;
      const net   = Math.max(qty * price - disc, 0);
      const el = document.getElementById(`line-total-${idx}`);
      if (el) el.value = '₦' + net.toFixed(2);
      recalcAll();
    }

    // Mirrors SaleModel::create - line discount, then the order discount pro-rata, then tax.
    function recalcAll() {
      const lines = [];
      document.querySelectorAll('.line-item').forEach(div => {
        const sel   = div.querySelector('select');
        const p     = productMap[sel?.value];
        const qty   = parseFloat(div.querySelector('[name$="[quantity]"]')?.value) || 0;
        const price = parseFloat(div.querySelector('[name$="[unit_price]"]')?.value) || 0;
        const disc  = parseFloat(div.querySelector('[name$="[discount]"]')?.value) || 0;
        const list  = qty * price;
        const factor = uomEnabled ? lineFactor(div) : 1;   // COGS is per BASE unit
        lines.push({
          list,
          discount: Math.min(Math.max(disc, 0), list),
          cogs: p ? qty * factor * p.cost_price : 0,
          rate: (taxEnabled && p) ? (parseFloat(taxRates[p.id]) || 0) : 0,
        });
      });

      const subtotal  = lines.reduce((s, l) => s + l.list, 0);
      const afterLine = lines.reduce((s, l) => s + (l.list - l.discount), 0);
      let orderDisc   = parseFloat(document.getElementById('order-discount')?.value) || 0;
      orderDisc = Math.min(Math.max(orderDisc, 0), afterLine);

      let revenue = 0, tax = 0, cogs = 0, discount = 0;
      lines.forEach(l => {
        const base  = l.list - l.discount;
        const share = afterLine > 0 ? orderDisc * (base / afterLine) : 0;
        const net   = base - share;
        revenue  += net;
        tax      += net * l.rate / 100;
        cogs     += l.cogs;
        discount += l.discount + share;
      });

      const set = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
      set('total-subtotal', '₦' + subtotal.toFixed(2));
      set('total-discount', '−₦' + discount.toFixed(2));
      set('total-revenue',  '₦' + revenue.toFixed(2));
      set('total-tax',      '₦' + tax.toFixed(2));
      set('total-gross',    '₦' + (revenue + tax).toFixed(2));
      set('total-cogs',     '₦' + cogs.toFixed(2));
      set('total-profit',   '₦' + (revenue - cogs).toFixed(2));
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
    $items = SaleModel::items($saleId);
    ob_start(); ?>
    <a href="<?= BASE_URL ?>/sales.php" class="text-sm text-blue-600 hover:underline mb-4 inline-block">← Back to Sales</a>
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
            <th class="text-right px-3 py-2 font-medium text-slate-600">Cost</th>
            <th class="text-right px-3 py-2 font-medium text-slate-600">Gross Profit</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($items as $item): ?>
          <tr>
            <td class="px-3 py-2"><?= e($item['product_name']) ?> <span class="text-slate-400 text-xs"><?= e($item['unit']) ?></span></td>
            <td class="px-3 py-2 text-right font-mono">
              <?php if (!empty($item['uom_id']) && $item['uom_quantity'] !== null): ?>
                <?= rtrim(rtrim(number_format((float)$item['uom_quantity'],2),'0'),'.') ?>
                <span class="text-xs text-slate-400">× <?= rtrim(rtrim(number_format((float)$item['uom_factor'],2),'0'),'.') ?> = <?= number_format($item['quantity'],2) ?></span>
              <?php else: ?><?= number_format($item['quantity'],2) ?><?php endif; ?>
            </td>
            <td class="px-3 py-2 text-right"><?= money($item['unit_price']) ?></td>
            <td class="px-3 py-2 text-right"><?= money($item['line_revenue']) ?></td>
            <td class="px-3 py-2 text-right text-red-600"><?= money($item['line_cogs']) ?></td>
            <td class="px-3 py-2 text-right text-green-700 font-medium"><?= money($item['line_gross_profit']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot class="border-t border-slate-200 font-semibold bg-slate-50">
          <tr>
            <td colspan="3" class="px-3 py-2"><?= (float)($sale['tax_total'] ?? 0) > 0 || (float)($sale['discount_total'] ?? 0) > 0 ? 'Net of tax' : 'Totals' ?></td>
            <td class="px-3 py-2 text-right"><?= money($sale['revenue']) ?></td>
            <td class="px-3 py-2 text-right text-red-600"><?= money($sale['cogs']) ?></td>
            <td class="px-3 py-2 text-right text-green-700"><?= money($sale['gross_profit']) ?></td>
          </tr>
          <?php if ((float)($sale['discount_total'] ?? 0) > 0): ?>
          <tr class="font-normal text-amber-700"><td colspan="3" class="px-3 py-1">Discount given</td><td class="px-3 py-1 text-right">−<?= money($sale['discount_total']) ?></td><td colspan="2"></td></tr>
          <?php endif; ?>
          <?php if ((float)($sale['tax_total'] ?? 0) > 0): ?>
          <tr class="font-normal"><td colspan="3" class="px-3 py-1 text-slate-600">Tax</td><td class="px-3 py-1 text-right"><?= money($sale['tax_total']) ?></td><td colspan="2"></td></tr>
          <tr class="border-t border-slate-200"><td colspan="3" class="px-3 py-2">Total charged</td><td class="px-3 py-2 text-right"><?= money($sale['gross_total']) ?></td><td colspan="2"></td></tr>
          <?php endif; ?>
        </tfoot>
      </table>
      <?php if ($sale['status'] === 'completed' && $sale['sale_date'] === date('Y-m-d')): ?>
      <form method="POST" onsubmit="return confirm('Void this sale? Inventory will be restored.')">
        <?= CSRF::field() ?>
        <input type="hidden" name="action" value="void">
        <input type="hidden" name="sale_id" value="<?= $sale['id'] ?>">
        <button type="submit" class="px-4 py-2 bg-red-100 hover:bg-red-200 text-red-700 rounded-lg text-sm font-medium">
          Void Sale
        </button>
      </form>
      <?php endif; ?>
    </div>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Sale Details', 'content' => $content]);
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
          <th class="text-right px-4 py-3 font-medium text-slate-600">Cost</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Gross Profit</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($sales)): ?>
        <tr><td colspan="9" class="px-4 py-10 text-center text-slate-400">No sales found.</td></tr>
        <?php else: foreach ($sales as $s): ?>
        <tr class="hover:bg-slate-50 <?= $s['status']==='cancelled'?'opacity-60':'' ?>">
          <td class="px-4 py-3 font-mono font-medium">#<?= $s['id'] ?></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['sale_date'] ?></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['customer_name'] ? e($s['customer_name']) : '<span class="text-slate-300">Walk-in</span>' ?></td>
          <td class="px-4 py-3 text-slate-600"><?= $s['created_by_username'] ? e($s['created_by_username']) : '<span class="text-slate-300">-</span>' ?></td>
          <td class="px-4 py-3 text-right font-medium"><?= money($s['revenue']) ?></td>
          <td class="px-4 py-3 text-right text-red-600"><?= money($s['cogs']) ?></td>
          <td class="px-4 py-3 text-right text-green-700 font-medium"><?= money($s['gross_profit']) ?></td>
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
