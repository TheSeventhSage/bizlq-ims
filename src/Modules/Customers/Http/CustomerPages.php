<?php
declare(strict_types=1);

namespace Ims\Modules\Customers\Http;

use Bizlq\Core\Kernel\{Context, Request, Response};
use Ims\Kernel\Page;

// Customers, invoices, the printable invoice, lookup and sync.
final class CustomerPages
{
    use Page;

    public function customers(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Customers are an Enterprise feature.');
        if ($this->q($req, 'action') === 'view' && $this->q($req, 'id') !== '') {
            $customer = \CustomerModel::find((int)$this->q($req, 'id'));
            if (!$customer) $this->notFound();
            $balance = \CustomerModel::balance((int)$customer['id']);
            $invoices = \InvoiceModel::forCustomer((int)$customer['id']);
            $hasOpen = (bool)array_filter($invoices, fn($i) => in_array($i['status'], ['unpaid', 'partial'], true));
            return $this->page('customers/view', compact('customer', 'balance', 'invoices', 'hasOpen'), $customer['name']);
        }
        $customers = \CustomerModel::all();
        return $this->page('customers/list', compact('customers'), 'Customers');
    }

    public function saveCustomer(Request $req, Context $ctx): Response
    {
        $action = $this->p($req, 'action');
        $ctx->authorize(match ($action) { 'payment' => 'payments.record', 'create' => 'customers.create', default => 'customers.manage' });
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Customers are an Enterprise feature.');
        if ($action === 'payment') {
            $cid = (int)$this->p($req, 'customer_id', '0');
            [$ok, $res] = \InvoiceModel::recordCustomerPayment($cid, \Sanitize::money($this->p($req, 'amount', '0')), $this->p($req, 'method', 'cash'),
                \Sanitize::string($this->p($req, 'reference'), 120), \Sanitize::string($this->p($req, 'note'), 255), \Sanitize::date($this->p($req, 'paid_on')) ?: null);
            return $this->result((bool)$ok, 'customers.php?action=view&id=' . $cid, 'Payment recorded.', (string)$res);
        }
        $data = [
            'name' => \Sanitize::string($this->p($req, 'name'), 160),
            'email' => \Sanitize::string($this->p($req, 'email'), 200),
            'phone' => \Sanitize::string($this->p($req, 'phone'), 60),
            'address' => \Sanitize::string($this->p($req, 'address'), 400),
            'credit_limit' => \Sanitize::money($this->p($req, 'credit_limit', '0')),
            'notes' => \Sanitize::string($this->p($req, 'notes'), 500),
            'is_active' => isset($req->post['is_active']) ? 1 : 0,
        ];
        $id = (int)$this->p($req, 'id', '0');
        [$ok, $e] = match ($action) {
            'create' => \CustomerModel::create($data),
            'update' => \CustomerModel::update($id, $data),
            'delete' => \CustomerModel::delete($id),
            'erase' => \CustomerModel::erase($id),
            default => [false, 'Unknown action.'],
        };
        // The sale screen adds customers by fetch and wants the row.
        if ($action === 'create' && $this->wantsJson($req)) {
            return $ok ? Response::json(['ok' => true, 'customer' => \CustomerModel::find((int)$e)]) : Response::json(['ok' => false, 'error' => (string)$e], 422);
        }
        return $this->result((bool)$ok, 'customers.php', 'Saved.', (string)$e);
    }

    public function invoices(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['customers.view', 'financials.view']);
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Invoicing is an Enterprise feature.');
        $action = $this->q($req, 'action');
        if ($action === 'view' && $this->q($req, 'id') !== '') {
            $inv = \InvoiceModel::find((int)$this->q($req, 'id'));
            if (!$inv) $this->notFound();
            $lines = $inv['sale_id'] ? \SaleModel::items((int)$inv['sale_id']) : [];
            $payments = \InvoiceModel::payments((int)$inv['id']);
            $outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
            $canPay = in_array($inv['status'], ['unpaid', 'partial'], true);
            return $this->page('invoices/view', compact('inv', 'lines', 'payments', 'outstanding', 'canPay'), $inv['invoice_number']);
        }
        if ($action === 'aged') {
            $aged = \CustomerModel::agedReceivables();
            return $this->page('invoices/aged', compact('aged'), 'Aged Receivables');
        }
        $page = max(1, (int)$this->q($req, 'page', '1'));
        $filters = ['status' => $this->q($req, 'status'), 'open' => isset($req->query['open']) ? 1 : 0];
        $result = \InvoiceModel::all($filters, $page);
        $outTotal = \InvoiceModel::totalOutstanding();
        $baseUrl = BASE_URL . '/invoices.php?' . http_build_query(array_filter(['status' => $filters['status'], 'open' => $filters['open']]));
        return $this->page('invoices/list', compact('page', 'filters', 'result', 'outTotal', 'baseUrl'), 'Invoices');
    }

    public function invoicePayment(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Invoicing is an Enterprise feature.');
        if ($this->p($req, 'action') !== 'payment') return $this->to('invoices.php');
        $invId = (int)$this->p($req, 'invoice_id', '0');
        [$ok, $e] = \InvoiceModel::recordPayment($invId, \Sanitize::money($this->p($req, 'amount', '0')), $this->p($req, 'method', 'cash'),
            \Sanitize::string($this->p($req, 'reference'), 120), \Sanitize::string($this->p($req, 'note'), 255), \Sanitize::date($this->p($req, 'paid_on')) ?: null);
        return $this->result((bool)$ok, 'invoices.php?action=view&id=' . $invId, 'Payment recorded.', (string)$e);
    }

    // The invoice as a document, and its email body.
    private function document(Context $ctx, array $inv): array
    {
        require_once FRONTEND_PATH . '/partials/document.php';
        $tid = $ctx->requireBusiness();
        $business = ($ctx->business['business_name'] ?? '') ?: 'BIZLQ';
        $lines = $inv['sale_id'] ? \SaleModel::items((int)$inv['sale_id']) : [];
        $outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
        $isReceipt = $inv['status'] === 'paid';
        $brand = \Ims\Modules\Settings\Branding::for($tid);
        $party = array_values(array_filter([$inv['customer_name'], $inv['customer_email'] ?? '', $inv['customer_phone'] ?? '', $inv['customer_address'] ?? '']));
        $invSale = $inv['sale_id'] ? \SaleModel::find((int)$inv['sale_id']) : null;
        [$docItems, $docTotals] = $invSale ? doc_sale_figures($invSale, $lines) : [[], [['Total', money($inv['total']), true]]];
        $day = fn(string $d) => (new \DateTimeImmutable($d))->format('d M Y');
        $meta = ['Date' => $day($inv['invoice_date'])];
        if (!empty($inv['due_date'])) $meta['Due'] = $day($inv['due_date']);
        $meta['Status'] = ucfirst($inv['status']);
        $body = doc_render([
            'kind' => $isReceipt ? 'Receipt' : 'Invoice', 'number' => $inv['invoice_number'], 'business' => $business,
            'logo' => $brand['logo'] ? BASE_URL . '/' . $brand['logo'] : null, 'color' => $brand['color'], 'powered' => $brand['powered'],
            'headline_label' => $isReceipt ? 'Paid in full' : 'Balance due', 'headline' => money($isReceipt ? $inv['total'] : $outstanding),
            'headline_color' => !$isReceipt && $outstanding > 0 ? '#B91C1C' : null,
            'headline_note' => !$isReceipt && !empty($inv['due_date']) ? 'Due by ' . $day($inv['due_date']) : '',
            'party_title' => 'Bill to', 'party' => $party, 'meta' => $meta, 'items' => $docItems,
            'totals' => array_merge($docTotals, [['Paid', money($inv['amount_paid']), false], ['Balance due', money($outstanding), true]]),
            'notes' => $inv['notes'] ?? '',
        ]);
        return [$business, $body];
    }

    public function printInvoice(Request $req, Context $ctx): Response
    {
        $this->any($ctx, ['customers.view', 'financials.view']);
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Invoicing is an Enterprise feature.');
        $inv = \InvoiceModel::find((int)$this->q($req, 'id', '0'));
        if (!$inv) $this->notFound();
        [$business, $body] = $this->document($ctx, $inv);
        $actions = '';
        if (!empty($inv['customer_email'])) {
            $actions = '<form method="POST" class="m-0" data-confirm="Email this invoice to ' . e($inv['customer_email']) . '?">' . \CSRF::field()
                     . '<input type="hidden" name="action" value="email"><button type="submit" class="btn btn-quiet">Email to customer</button></form>';
        }
        ob_start();
        doc_page($inv['invoice_number'] . ' - ' . $business, $body, BASE_URL . '/invoices.php?action=view&id=' . (int)$inv['id'], $actions, \Flash::get());
        return Response::html((string)ob_get_clean());
    }

    public function emailInvoice(Request $req, Context $ctx): Response
    {
        if (!$this->enterprise($ctx)) return $this->to('index.php', 'error', 'Invoicing is an Enterprise feature.');
        $inv = \InvoiceModel::find((int)$this->q($req, 'id', '0'));
        if (!$inv) $this->notFound();
        $back = 'invoice_print.php?id=' . (int)$inv['id'];
        if ($this->p($req, 'action') !== 'email') return $this->to($back);
        if (empty($inv['customer_email'])) return $this->to($back, 'error', 'This customer has no email address on file.');
        [$business, $body] = $this->document($ctx, $inv);
        $sent = \Mailer::sendInvoice($inv['customer_email'], $inv['customer_name'], $inv['invoice_number'], $business, $body);
        return $this->result($sent, $back, 'Invoice emailed to ' . $inv['customer_email'] . '.', 'Could not send the email - check the mail settings (logged).');
    }

    // The sale screen's live fill-in; JSON only.
    public function lookup(Request $req, Context $ctx): Response
    {
        if ($ctx->userId === null) return Response::json(['error' => 'Sign in first.'], 401);
        if (!$ctx->can('sales.record') && !$ctx->can('crm.view')) {
            \Permission::recordDenial('sales.record|crm.view');
            return Response::json(['error' => 'You do not have permission to look up customers.'], 403);
        }
        $tid = $ctx->requireBusiness();
        if (!\Crm::tenantEnabled($tid)) $this->notFound();
        if (!\RateLimiter::check('lookup:' . $ctx->userId, 120, 60)) return Response::json(['error' => 'Too many lookups. Wait a moment.'], 429);
        $phone = \Phone::normalize($this->q($req, 'phone'));
        if ($phone === null) return Response::json(['valid' => false, 'phone' => null, 'found' => false]);
        $out = \LookupModel::local($tid, $phone);
        if ($this->q($req, 'enrich') === '1' && $out['enrich']) $out['crm'] = \LookupModel::enrich($tid, $phone);
        return Response::json($out);
    }

    public function sync(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        if (!\Crm::tenantEnabled($tid)) $this->notFound();
        $st = \FeedModel::stats($tid);
        $failures = \FeedModel::failures($tid);
        $age = $st['oldest_pending_age_s'];
        $ageText = $age === null ? 'nothing waiting' : ($age < 90 ? $age . ' seconds' : ($age < 5400 ? round($age / 60) . ' minutes' : round($age / 3600, 1) . ' hours'));
        // Not collected for fifteen minutes.
        $late = $age !== null && $age > 900;
        return $this->page('customers/sync', compact('st', 'failures', 'age', 'ageText', 'late'), 'Customer sync');
    }

    public function resend(Request $req, Context $ctx): Response
    {
        $tid = $ctx->requireBusiness();
        if (!\Crm::tenantEnabled($tid)) $this->notFound();
        if ($this->p($req, 'action') !== 'resend') return $this->to('customer_sync.php');
        $entity = in_array($this->p($req, 'entity'), ['sale', 'customer'], true) ? $this->p($req, 'entity') : '';
        $id = \Sanitize::int($this->p($req, 'entity_id', '0'));
        if ($entity !== '' && $id > 0 && \FeedModel::resend($tid, $entity, $id)) {
            \AuditModel::log('crm.resend', $entity, $id, null, null, $tid);
            return $this->to('customer_sync.php', 'success', 'Queued again. The Customers app reads it at its next run.');
        }
        return $this->to('customer_sync.php', 'error', 'That record could not be queued again.');
    }
}
