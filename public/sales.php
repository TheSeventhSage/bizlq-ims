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

if (in_array($_GET['ajax'] ?? '', ['search', 'items'], true)) {
    $sLoc = null;
    if (Tier::feature('locations') && !empty($_GET['loc'])) {
        $sLoc = (int)$_GET['loc'];
        if (!Permission::canUseLocation($sLoc, Tenant::id())) jsonResponse(['items' => [], 'error' => 'No access to that location.'], 403);
    }
    $opt = ['money' => $canMoney, 'tax' => Tier::feature('tax'), 'uom' => Tier::feature('uom')];
    try {
        $found = $_GET['ajax'] === 'items'
            ? Ims\Modules\Sales\SaleCatalog::byIds(Tenant::id(), (is_string($_GET['ids'] ?? null) ? explode(',', $_GET['ids']) : []), $sLoc, $opt)
            : Ims\Modules\Sales\SaleCatalog::search(Tenant::id(), is_string($_GET['q'] ?? null) ? $_GET['q'] : '', (int)($_GET['cat'] ?? 0), $sLoc, $opt);
    } catch (RuntimeException $e) {
        jsonResponse(['items' => [], 'error' => $e->getMessage()], 422);
    }
    jsonResponse(['items' => $found]);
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
        redirect('sales.php?action=new');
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
    $custEnabled = Tier::feature('customers');
    $customers   = $custEnabled ? CustomerModel::all(null, true) : [];
    $taxEnabled  = Tier::feature('tax');
    $uomEnabled  = Tier::feature('uom');
    $scanEnabled = Tier::feature('barcodes');
    $saleLocs    = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
    $locChoice   = count($saleLocs) > 1 || (Permission::allowedLocationIds() !== null && count($saleLocs) >= 1);
    $mainLocId   = (int)(LocationModel::mainId() ?? 0);
    if ($saleLocs && !in_array($mainLocId, array_map(fn($l) => (int)$l['id'], $saleLocs), true)) $mainLocId = (int)$saleLocs[0]['id'];
    $vatInclusive = (bool)Database::fetchValue('SELECT vat_inclusive FROM tenants WHERE id = ?', [Tenant::id()]);
    $me = UserModel::find((int)($_SESSION['user_id'] ?? 0));
    $skipPreview = !empty($me['hide_sale_summary_modal']);
    $cats = Database::fetchAll('SELECT c.id, c.name FROM categories c WHERE c.tenant_id = ? AND EXISTS (SELECT 1 FROM products p WHERE p.category_id = c.id AND p.tenant_id = c.tenant_id AND p.is_deleted = 0) ORDER BY c.name', [Tenant::id()]);
    ob_start();
    require FRONTEND_PATH . '/pages/sales/new.php';
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'New sale', 'content' => $content]);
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
      <?php elseif ($sale['status'] === 'completed' && Permission::can('returns.create')): ?>
      <a href="<?= BASE_URL ?>/returns.php?action=new&amp;sale_id=<?= (int)$sale['id'] ?>" class="mb-6 inline-flex items-center min-h-[44px] px-4 rounded-lg border border-line text-sm font-semibold text-ink hover:bg-surface-2">Refund items</a>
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
    require_once FRONTEND_PATH . '/partials/document.php';
    $brand  = Ims\Modules\Settings\Branding::for(Tenant::id());
    [$docItems, $totals] = doc_sale_figures($sale, $items);
    $party = Tier::feature('customers') && $sale['customer_name'] ? [$sale['customer_name']] : [];
    $body = doc_render([
        'kind' => 'Receipt', 'number' => 'Sale #' . $sale['id'], 'business' => $business,
        'logo' => $brand['logo'] ? BASE_URL . '/' . $brand['logo'] : null, 'color' => $brand['color'], 'powered' => $brand['powered'],
        'headline_label' => ($sale['payment_type'] ?? '') === 'credit' ? 'Amount due' : 'Amount paid', 'headline' => money((int)$sale['gross_total']),
        'headline_note' => doc_pay_label($sale),
        'party_title' => 'Customer', 'party' => $party,
        'meta' => ['Date' => date('d M Y', strtotime($sale['sale_date'])), 'Time' => date('H:i', strtotime($sale['created_at']))],
        'items' => $docItems,
        'totals' => $totals,
    ]);
    $flash = Flash::get();
    $clear = ($flash['type'] ?? '') === 'success' ? '<span hidden data-clear-storage="ims-sale-' . (int)Tenant::id() . '-' . (int)($_SESSION['user_id'] ?? 0) . '"></span>' : '';
    doc_page('Sale #' . $sale['id'] . ' - ' . $business, $body, BASE_URL . '/sales.php?action=view&id=' . (int)$sale['id'], $clear, $flash);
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
<div class="flex flex-wrap items-start gap-4 mb-5">
  <div class="min-w-0">
    <h1 class="text-2xl font-bold tracking-tight text-ink">Sales</h1>
    <p class="mt-1 text-base text-ink-3">Every sale, newest first.</p>
  </div>
  <?php if ($dayOpen): ?>
  <a href="?action=new" class="ml-auto inline-flex items-center gap-2 h-11 px-4 rounded-lg bg-primary text-primary-fg text-base font-semibold hover:bg-primary-strong"><?= ui_icon('plus', 'w-5 h-5', 2) ?> New sale</a>
  <?php else: ?>
  <span class="ml-auto inline-flex items-center h-11 px-4 rounded-lg bg-surface-3 text-ink-3 text-base font-semibold" title="No business day is open.">Day not open</span>
  <?php endif; ?>
</div>

<form method="GET" class="mb-5 grid grid-cols-2 sm:flex sm:flex-wrap gap-3">
  <label class="text-sm text-ink-3">From<input type="date" name="from" value="<?= e($filters['from']) ?>" class="mt-1 block w-full sm:w-44 h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink"></label>
  <label class="text-sm text-ink-3">To<input type="date" name="to" value="<?= e($filters['to']) ?>" class="mt-1 block w-full sm:w-44 h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink"></label>
  <label class="text-sm text-ink-3">Status<select name="status" class="mt-1 block w-full sm:w-44 h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink">
    <option value="">All</option>
    <option value="completed" <?= $filters['status']==='completed'?'selected':''?>>Completed</option>
    <option value="cancelled" <?= $filters['status']==='cancelled'?'selected':''?>>Voided</option>
  </select></label>
  <div class="flex items-end"><button type="submit" class="w-full sm:w-auto h-11 px-5 rounded-lg border border-line bg-surface text-base font-semibold text-ink hover:bg-surface-2">Filter</button></div>
</form>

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
