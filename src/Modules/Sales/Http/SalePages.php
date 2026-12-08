<?php
declare(strict_types=1);

namespace Ims\Modules\Sales\Http;

use Bizlq\Core\Database;
use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;
use Ims\Modules\Sales\SaleCatalog;
use Ims\Modules\Stock\Serials;

// Sales: the till, the list, one sale and its receipt.
final class SalePages
{
    use Page;

    private const CLOSED = 'No active business day. Open the day from the dashboard before recording sales.';

    public function show(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['sales.record', 'sales.view_all']);
        $tid = $ctx->requireBusiness();
        if (($ajax = $this->q($req, 'ajax')) !== '') return $this->lookup($req, $ctx, $tid, $ajax);
        $action = $this->q($req, 'action', 'list');
        $id = (int)$this->q($req, 'id', '0');
        if ($action === 'new') return $this->till($ctx, $tid);
        if ($action === 'view' && $id > 0) return $this->detail($req, $ctx, $tid, $id);
        if ($action === 'receipt' && $id > 0) return $this->receipt($ctx, $tid, $id);

        $filters = [
            'from' => \Sanitize::date($this->q($req, 'from')) ?? '',
            'to' => \Sanitize::date($this->q($req, 'to')) ?? '',
            'status' => $this->q($req, 'status'),
        ];
        $result = \SaleModel::all($filters, max(1, (int)$this->q($req, 'page', '1')));
        $sales = $result['data'];
        $pg = $result['pagination'];
        $baseUrl = BASE_URL . '/sales.php?' . http_build_query(array_filter($filters));
        $canMoney = $ctx->can('financials.view');
        $dayOpen = \ReconPolicy::salesAllowed();
        return $this->page('sales/list', compact('filters', 'sales', 'pg', 'baseUrl', 'canMoney', 'dayOpen'), 'Sales');
    }

    public function save(Request $req, Context $ctx): Response
    {
        $action = $this->p($req, 'action');
        $ctx->authorize($action === 'void' ? 'sales.void' : 'sales.record');
        $tid = $ctx->requireBusiness();
        if ($action === 'create_sale') return $this->record($req, $ctx);
        $id = (int)$this->p($req, 'sale_id', '0');
        if ($action === 'void') {
            $r = \SaleModel::void($id);
            return $this->result((bool)$r['success'], 'sales.php', "Sale #{$id} voided.", (string)($r['error'] ?? ''));
        }
        if ($action === 'save_note') {
            \SaleModel::appendNote($id, \Sanitize::string($this->p($req, 'note'), 500));
            return $this->to('sales.php?action=view&id=' . $id);
        }
        return $this->to('sales.php');
    }

    private function record(Request $req, Context $ctx): Response
    {
        if (!\ReconPolicy::salesAllowed()) return $this->to('sales.php', 'error', self::CLOSED);
        $date = \Sanitize::date($this->p($req, 'sale_date')) ?? $ctx->today();
        $tax = $ctx->feature('tax'); $uom = $ctx->feature('uom');
        $items = [];
        foreach (is_array($req->post['items'] ?? null) ? $req->post['items'] : [] as $item) {
            if (!is_array($item) || empty($item['product_id']) || empty($item['quantity'])) continue;
            $items[] = [
                'product_id' => \Sanitize::int($item['product_id']),
                'quantity' => \Sanitize::decimal($item['quantity']),
                'unit_price' => \Sanitize::money($item['unit_price'] ?? 0),
                'discount' => $tax ? \Sanitize::money($item['discount'] ?? 0) : 0,
                'uom_id' => $uom ? ((int)($item['uom_id'] ?? 0) ?: null) : null,
                'free' => !empty($req->post['free_items']),
                'serials' => (string)($item['serials'] ?? ''),
            ];
        }
        if (!$items) return $this->to('sales.php?action=new', 'error', 'Add at least one product to the sale.');
        $method = $this->p($req, 'payment_method', 'cash');
        $opts = ['require_serials' => true, 'idem_key' => \Sanitize::string($this->p($req, 'idem_key'), 64), 'method' => in_array($method, ['cash', 'pos', 'transfer', 'ussd'], true) ? $method : 'cash'];
        if ($ctx->feature('customers') && (int)$this->p($req, 'customer_id', '0') > 0) {
            $opts['customer_id'] = (int)$this->p($req, 'customer_id');
            $opts['credit'] = $this->p($req, 'payment_type', 'cash') === 'credit';
            $opts['due_date'] = \Sanitize::date($this->p($req, 'due_date')) ?: null;
            $opts['credit_override'] = !empty($req->post['credit_override']);
        }
        if ($tax && $this->p($req, 'order_discount') !== '') $opts['order_discount'] = \Sanitize::money($this->p($req, 'order_discount'));
        if ($ctx->feature('locations') && (int)$this->p($req, 'location_id', '0') > 0) $opts['location_id'] = (int)$this->p($req, 'location_id');
        if (\Crm::tenantEnabled()) {
            $opts['customer_phone'] = \Sanitize::string($this->p($req, 'customer_phone'), 30);
            $opts['customer_name'] = \Sanitize::string($this->p($req, 'customer_name'), 160);
        }
        $result = \SaleModel::create($date, $items, \Sanitize::string($this->p($req, 'notes')), $opts);
        if (!$result['success']) return $this->to('sales.php?action=new', 'error', (string)$result['error']);
        // The preview's "don't show again" box.
        if (!empty($req->post['hide_preview_again'])) \UserModel::setHideSummaryModal((int)$ctx->userId, true);
        $msg = "Sale #{$result['sale_id']} recorded successfully." . (!empty($result['invoice_id']) ? ' Invoice raised.' : '');
        return $this->to('sales.php?action=receipt&id=' . $result['sale_id'], 'success', $msg);
    }

    // The till's live product search and scans; JSON only.
    private function lookup(Request $req, Context $ctx, int $tid, string $ajax): Response
    {
        $canMoney = $ctx->can('financials.view');
        if ($ajax === 'product') {
            $p = \ProductModel::find((int)$this->q($req, 'pid', '0'));
            return Response::json($p ? ['id' => $p['id'], 'name' => $p['name'], 'unit' => $p['unit'], 'selling_price' => $p['selling_price'],
                'cost_price' => $canMoney ? $p['cost_price'] : null, 'quantity' => $p['quantity']] : ['error' => 'Not found']);
        }
        if ($ajax === 'scan') {
            $hit = $ctx->feature('barcodes') ? \BarcodeModel::resolve($this->q($req, 'code')) : null;
            if ($hit) return Response::json(['product_id' => (int)$hit['product_id'], 'uom_id' => $hit['uom_id'] ? (int)$hit['uom_id'] : null]);
            $unit = Serials::lookupInStock($tid, $this->q($req, 'code'));
            return Response::json($unit ? ['product_id' => $unit['product_id'], 'uom_id' => null, 'serial' => $unit['serial']] : ['error' => 'No product matches that code.']);
        }
        if ($ajax === 'serials') return Response::json(['serials' => Serials::inStock($tid, (int)$this->q($req, 'pid', '0'))]);
        if ($ajax !== 'search' && $ajax !== 'items') return Response::json(['error' => 'Unknown lookup.'], 404);
        $loc = null;
        if ($ctx->feature('locations') && (int)$this->q($req, 'loc', '0') > 0) {
            $loc = (int)$this->q($req, 'loc');
            if (!\Permission::canUseLocation($loc, $tid)) return Response::json(['items' => [], 'error' => 'No access to that location.'], 403);
        }
        $opt = ['money' => $canMoney, 'tax' => $ctx->feature('tax'), 'uom' => $ctx->feature('uom')];
        try {
            $found = $ajax === 'items'
                ? SaleCatalog::byIds($tid, explode(',', $this->q($req, 'ids')), $loc, $opt)
                : SaleCatalog::search($tid, $this->q($req, 'q'), (int)$this->q($req, 'cat', '0'), $loc, $opt);
        } catch (\RuntimeException $e) {
            return Response::json(['items' => [], 'error' => $e->getMessage()], 422);
        }
        return Response::json(['items' => $found]);
    }

    private function till(Context $ctx, int $tid): Response
    {
        $ctx->authorize('sales.record');
        if (!\ReconPolicy::salesAllowed()) return $this->to('sales.php', 'error', self::CLOSED);
        $custEnabled = $ctx->feature('customers');
        $customers = $custEnabled ? \CustomerModel::all(null, true) : [];
        $canAddCustomer = $custEnabled && $ctx->can('customers.create');
        $taxEnabled = $ctx->feature('tax');
        $uomEnabled = $ctx->feature('uom');
        $scanEnabled = $ctx->feature('barcodes');
        $saleLocs = $ctx->feature('locations') ? \Permission::filterLocations(\LocationModel::all(null, true)) : [];
        $locChoice = count($saleLocs) > 1 || (\Permission::allowedLocationIds() !== null && count($saleLocs) >= 1);
        $mainLocId = (int)(\LocationModel::mainId() ?? 0);
        if ($saleLocs && !in_array($mainLocId, array_map(fn($l) => (int)$l['id'], $saleLocs), true)) $mainLocId = (int)$saleLocs[0]['id'];
        $vatInclusive = (bool)\Ims\Modules\Settings\SettingsService::valueOf($tid, 'tax.vat_inclusive');
        $me = \UserModel::find((int)$ctx->userId);
        $skipPreview = !empty($me['hide_sale_summary_modal']);
        $cats = Database::fetchAll('SELECT c.id, c.name FROM categories c WHERE c.tenant_id = ? AND EXISTS (SELECT 1 FROM products p WHERE p.category_id = c.id AND p.tenant_id = c.tenant_id AND p.is_deleted = 0) ORDER BY c.name', [$tid]);
        $crmOn = \Crm::tenantEnabled();
        $dayOpen = true;
        $canMoney = $ctx->can('financials.view');
        $cartKey = 'ims-sale-' . $tid . '-' . (int)$ctx->userId;
        return $this->page('sales/new', compact('cartKey', 'custEnabled', 'customers', 'canAddCustomer', 'taxEnabled', 'uomEnabled', 'scanEnabled', 'saleLocs', 'locChoice', 'mainLocId',
            'vatInclusive', 'skipPreview', 'cats', 'crmOn', 'dayOpen', 'canMoney'), 'New sale');
    }

    private function detail(Request $req, Context $ctx, int $tid, int $id): Response
    {
        $sale = \SaleModel::find($id) ?? $this->notFound();
        $items = \SaleModel::items($id);
        $summary = \SaleModel::summary($id);
        $back = [BASE_URL . '/sales.php', 'Back to Sales'];
        if ($this->q($req, 'back') === 'financial') {
            $bq = array_filter(['daily' => \Sanitize::date($this->q($req, 'daily')), 'from' => \Sanitize::date($this->q($req, 'from')), 'to' => \Sanitize::date($this->q($req, 'to'))]);
            $back = [BASE_URL . '/financial.php?' . http_build_query($bq) . '#daily-summary', 'Back to Daily Summary'];
        }
        $saleCustomer = $saleInvoice = null;
        if (!empty($sale['customer_id']) && $ctx->feature('customers')) {
            $saleCustomer = \CustomerModel::find((int)$sale['customer_id']);
            $saleInvoice = Database::fetchOne('SELECT id, invoice_number FROM invoices WHERE sale_id = ? AND tenant_id = ?', [$sale['id'], $tid]) ?: null;
        }
        $canVoid = $sale['status'] === 'completed' && $sale['sale_date'] === \Ims\Modules\Day\Day::businessDate($tid, $ctx->today())
            && !\Ims\Modules\Returns\Returns::hasReturns($tid, (int)$sale['id']);
        $canRefund = !$canVoid && $sale['status'] === 'completed' && $ctx->can('returns.create');
        require_once FRONTEND_PATH . '/partials/document.php';
        $payLabel = doc_pay_label($sale);
        $crmOn = \Crm::tenantEnabled();
        $canMoney = $ctx->can('financials.view');
        $serials = Serials::forSaleItems($tid, array_column($items, 'id'));
        return $this->page('sales/view', compact('sale', 'items', 'summary', 'back', 'saleCustomer', 'saleInvoice', 'canVoid', 'canRefund', 'payLabel', 'crmOn', 'canMoney', 'serials'), 'Sale Details');
    }

    // A printable receipt, outside the app shell.
    private function receipt(Context $ctx, int $tid, int $id): Response
    {
        $sale = \SaleModel::find($id) ?? $this->notFound();
        $items = \SaleModel::items($id);
        $business = ($ctx->business['business_name'] ?? '') ?: 'BIZLQ';
        require_once FRONTEND_PATH . '/partials/document.php';
        $brand = \Ims\Modules\Settings\Branding::for($tid);
        [$docItems, $totals] = doc_sale_figures($sale, $items, Serials::forSaleItems($tid, array_column($items, 'id')));
        $body = doc_render([
            'kind' => 'Receipt', 'number' => 'Sale #' . $sale['id'], 'business' => $business,
            'logo' => $brand['logo'] ? BASE_URL . '/' . $brand['logo'] : null, 'color' => $brand['color'], 'powered' => $brand['powered'],
            'headline_label' => ($sale['payment_type'] ?? '') === 'credit' ? 'Amount due' : 'Amount paid', 'headline' => money((int)$sale['gross_total']),
            'headline_note' => doc_pay_label($sale),
            'party_title' => 'Customer', 'party' => $ctx->feature('customers') && $sale['customer_name'] ? [$sale['customer_name']] : [],
            'meta' => ['Date' => (new \DateTimeImmutable($sale['sale_date']))->format('d M Y'), 'Time' => (new \DateTimeImmutable($sale['created_at']))->format('H:i')],
            'items' => $docItems,
            'totals' => $totals,
        ]);
        $flash = \Flash::get();
        // A saved sale clears the till's stored cart.
        $clear = ($flash['type'] ?? '') === 'success' ? '<span hidden data-clear-storage="ims-sale-' . $tid . '-' . (int)$ctx->userId . '"></span>' : '';
        ob_start();
        doc_page('Sale #' . $sale['id'] . ' - ' . $business, $body, BASE_URL . '/sales.php?action=view&id=' . (int)$sale['id'], $clear, $flash);
        return Response::html((string)ob_get_clean());
    }
}
