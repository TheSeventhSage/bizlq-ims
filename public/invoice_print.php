<?php
/**
 * Printable invoice / receipt (FR-CUST-05). A clean, self-contained page the browser can
 * "Save as PDF" (window.print), and which MAY be emailed to the customer. Enterprise;
 * requires 'customers.manage'. A true server-side PDF library is a Phase 10 polish - the
 * browser's print-to-PDF covers the requirement without adding a dependency.
 */
require_once __DIR__ . '/../src/bootstrap.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Invoicing is an Enterprise feature.'); redirect('index.php'); }

$inv = InvoiceModel::find((int)($_GET['id'] ?? 0));
if (!$inv) { http_response_code(404); require_once VIEW_PATH . '/view_helper.php'; require VIEW_PATH . '/errors/404.php'; exit; }

$business = Database::fetchValue('SELECT business_name FROM tenants WHERE id = ?', [Tenant::id()]) ?: 'BIZLQ';
$lines    = $inv['sale_id'] ? SaleModel::items((int)$inv['sale_id']) : [];
$outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
$isReceipt   = $inv['status'] === 'paid';

require_once FRONTEND_PATH . '/partials/document.php';
$brand = Ims\Modules\Settings\Branding::for(Tenant::id());
$party = array_values(array_filter([$inv['customer_name'], $inv['customer_email'] ?? '', $inv['customer_phone'] ?? '', $inv['customer_address'] ?? '']));
$invSale = $inv['sale_id'] ? SaleModel::find((int)$inv['sale_id']) : null;
[$docItems, $docTotals] = $invSale ? doc_sale_figures($invSale, $lines) : [[], [['Total', money($inv['total']), true]]];
$meta = ['Date' => date('d M Y', strtotime($inv['invoice_date']))];
if (!empty($inv['due_date'])) $meta['Due'] = date('d M Y', strtotime($inv['due_date']));
$meta['Status'] = ucfirst($inv['status']);
$body = doc_render([
    'kind' => $isReceipt ? 'Receipt' : 'Invoice', 'number' => $inv['invoice_number'], 'business' => $business,
    'logo' => $brand['logo'] ? BASE_URL . '/' . $brand['logo'] : null, 'color' => $brand['color'], 'powered' => $brand['powered'],
    'headline_label' => $isReceipt ? 'Paid in full' : 'Balance due', 'headline' => money($isReceipt ? $inv['total'] : $outstanding),
    'headline_color' => !$isReceipt && $outstanding > 0 ? '#B91C1C' : null,
    'headline_note' => !$isReceipt && !empty($inv['due_date']) ? 'Due by ' . date('d M Y', strtotime($inv['due_date'])) : '',
    'party_title' => 'Bill to', 'party' => $party, 'meta' => $meta,
    'items' => $docItems,
    'totals' => array_merge($docTotals, [['Paid', money($inv['amount_paid']), false], ['Balance due', money($outstanding), true]]),
    'notes' => $inv['notes'] ?? '',
]);

// Email action (FR-CUST-05).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'email') {
    CSRF::require();
    if (empty($inv['customer_email'])) {
        Flash::error('This customer has no email address on file.');
    } else {
        $sent = Mailer::sendInvoice($inv['customer_email'], $inv['customer_name'], $inv['invoice_number'], $business, $body);
        $sent ? Flash::success('Invoice emailed to ' . $inv['customer_email'] . '.')
              : Flash::error('Could not send the email - check the mail settings (logged).');
    }
    redirect('invoice_print.php?id=' . $inv['id']);
}

$actions = '';
if (!empty($inv['customer_email'])) {
    $actions = '<form method="POST" style="margin:0" data-confirm="Email this invoice to ' . e($inv['customer_email']) . '?">' . CSRF::field()
             . '<input type="hidden" name="action" value="email"><button type="submit" class="btn btn-quiet">Email to customer</button></form>';
}
doc_page($inv['invoice_number'] . ' - ' . $business, $body, BASE_URL . '/invoices.php?action=view&id=' . (int)$inv['id'], $actions, Flash::get());
