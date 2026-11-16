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

    $back = [BASE_URL . '/sales.php', 'Back to Sales'];
    if (($_GET['back'] ?? '') === 'financial') {
        $bq   = array_filter(['daily' => Sanitize::date($_GET['daily'] ?? ''), 'from' => Sanitize::date($_GET['from'] ?? ''), 'to' => Sanitize::date($_GET['to'] ?? '')]);
        $back = [BASE_URL . '/financial.php?' . http_build_query($bq) . '#daily-summary', 'Back to Daily Summary'];
    }
    $saleCustomer = $saleInvoice = null;
    if (!empty($sale['customer_id']) && Tier::feature('customers')) {
        $saleCustomer = CustomerModel::find((int)$sale['customer_id']);
        $saleInvoice  = Database::fetchOne('SELECT id, invoice_number FROM invoices WHERE sale_id = ? AND tenant_id = ?', [$sale['id'], Tenant::id()]) ?: null;
    }
    $canVoid   = $sale['status'] === 'completed' && $sale['sale_date'] === \Ims\Modules\Day\Day::businessDate(Tenant::id(), date('Y-m-d'))
              && !\Ims\Modules\Returns\Returns::hasReturns(Tenant::id(), (int)$sale['id']);
    $canRefund = !$canVoid && $sale['status'] === 'completed' && Permission::can('returns.create');
    require_once FRONTEND_PATH . '/partials/document.php';
    $payLabel  = doc_pay_label($sale);

    ob_start();
    require FRONTEND_PATH . '/pages/sales/view.php';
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

ob_start();
require FRONTEND_PATH . '/pages/sales/list.php';
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Sales', 'content' => $content]);
