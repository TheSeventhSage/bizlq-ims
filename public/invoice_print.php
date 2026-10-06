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
Permission::require('customers.manage');

$inv = InvoiceModel::find((int)($_GET['id'] ?? 0));
if (!$inv) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }

$business = Database::fetchValue('SELECT business_name FROM tenants WHERE id = ?', [Tenant::id()]) ?: 'BIZLQ';
$lines    = $inv['sale_id'] ? SaleModel::items((int)$inv['sale_id']) : [];
$outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
$isReceipt   = $inv['status'] === 'paid';

/** Render the invoice body as standalone HTML (shared by the on-screen page and the email). */
function renderInvoiceHtml(array $inv, array $lines, string $business, float $outstanding, bool $isReceipt): string
{
    $title = $isReceipt ? 'RECEIPT' : 'INVOICE';
    ob_start(); ?>
    <div style="font-family:Arial,Helvetica,sans-serif;max-width:680px;margin:0 auto;color:#0f172a;padding:24px">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;border-bottom:2px solid #e2e8f0;padding-bottom:16px;margin-bottom:20px">
        <div>
          <div style="font-size:20px;font-weight:bold;color:#4338ca"><?= e($business) ?></div>
          <div style="font-size:12px;color:#64748b;margin-top:4px">Invoice issued via BIZLQ</div>
        </div>
        <div style="text-align:right">
          <div style="font-size:22px;font-weight:bold;letter-spacing:1px;color:#0f172a"><?= $title ?></div>
          <div style="font-size:13px;color:#334155;margin-top:2px"><?= e($inv['invoice_number']) ?></div>
        </div>
      </div>

      <div style="display:flex;justify-content:space-between;margin-bottom:20px;font-size:13px">
        <div>
          <div style="color:#94a3b8;font-size:11px;text-transform:uppercase;margin-bottom:4px">Bill to</div>
          <div style="font-weight:bold"><?= e($inv['customer_name']) ?></div>
          <?php if (!empty($inv['customer_email'])): ?><div style="color:#475569"><?= e($inv['customer_email']) ?></div><?php endif; ?>
          <?php if (!empty($inv['customer_phone'])): ?><div style="color:#475569"><?= e($inv['customer_phone']) ?></div><?php endif; ?>
          <?php if (!empty($inv['customer_address'])): ?><div style="color:#475569"><?= e($inv['customer_address']) ?></div><?php endif; ?>
        </div>
        <div style="text-align:right;color:#475569">
          <div>Invoice date: <strong><?= e($inv['invoice_date']) ?></strong></div>
          <?php if (!empty($inv['due_date'])): ?><div>Due date: <strong><?= e($inv['due_date']) ?></strong></div><?php endif; ?>
          <div>Status: <strong><?= ucfirst($inv['status']) ?></strong></div>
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
          <?php if ($lines): foreach ($lines as $l): ?>
          <tr style="border-bottom:1px solid #e2e8f0">
            <td style="padding:8px 10px"><?= e($l['product_name']) ?></td>
            <td style="padding:8px 10px;text-align:right"><?= number_format($l['quantity'], 2) ?></td>
            <td style="padding:8px 10px;text-align:right"><?= money($l['unit_price']) ?></td>
            <td style="padding:8px 10px;text-align:right"><?= money($l['line_revenue']) ?></td>
          </tr>
          <?php endforeach; else: ?>
          <tr><td colspan="4" style="padding:12px 10px;color:#94a3b8">Invoice total</td></tr>
          <?php endif; ?>
        </tbody>
      </table>

      <div style="margin-left:auto;width:260px;font-size:13px">
        <div style="display:flex;justify-content:space-between;padding:4px 0"><span style="color:#64748b">Total</span><strong><?= money($inv['total']) ?></strong></div>
        <div style="display:flex;justify-content:space-between;padding:4px 0"><span style="color:#64748b">Paid</span><span style="color:#15803d"><?= money($inv['amount_paid']) ?></span></div>
        <div style="display:flex;justify-content:space-between;padding:8px 0;border-top:1px solid #e2e8f0;font-weight:bold">
          <span>Balance due</span><span style="color:<?= $outstanding > 0 ? '#dc2626' : '#0f172a' ?>"><?= money($outstanding) ?></span>
        </div>
      </div>

      <?php if (!empty($inv['notes'])): ?><p style="font-size:12px;color:#64748b;margin-top:20px"><?= e($inv['notes']) ?></p><?php endif; ?>
      <p style="font-size:11px;color:#94a3b8;margin-top:28px;border-top:1px solid #e2e8f0;padding-top:12px">Thank you for your business.</p>
    </div>
    <?php
    return ob_get_clean();
}

$body = renderInvoiceHtml($inv, $lines, $business, $outstanding, $isReceipt);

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

$flash = Flash::get();
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($inv['invoice_number']) ?> - <?= e($business) ?></title>
<style>
  body{margin:0;background:#f8fafc}
  .toolbar{max-width:680px;margin:16px auto;display:flex;gap:8px;justify-content:flex-end;padding:0 24px}
  .btn{padding:8px 16px;border-radius:8px;font-size:13px;font-weight:600;border:0;cursor:pointer;text-decoration:none;display:inline-block}
  .btn-print{background:#4338ca;color:#fff}
  .btn-email{background:#059669;color:#fff}
  .btn-back{background:#e2e8f0;color:#334155}
  .sheet{background:#fff;max-width:680px;margin:0 auto;box-shadow:0 1px 3px rgba(0,0,0,.1);border-radius:8px}
  .flash{max-width:680px;margin:8px auto;padding:10px 16px;border-radius:8px;font-size:13px}
  .flash.success{background:#dcfce7;color:#166534}
  .flash.error{background:#fee2e2;color:#991b1b}
  @media print{.toolbar,.flash{display:none}body{background:#fff}.sheet{box-shadow:none}}
</style>
<script src="<?= BASE_URL ?>/assets/js/ui.js" defer></script>
</head>
<body>
  <?php if ($flash): ?><div class="flash <?= e($flash['type']) ?>"><?= e($flash['msg']) ?></div><?php endif; ?>
  <div class="toolbar">
    <a href="<?= BASE_URL ?>/invoices.php?action=view&id=<?= $inv['id'] ?>" class="btn btn-back">← Back</a>
    <?php if (!empty($inv['customer_email'])): ?>
    <form method="POST" style="margin:0" data-confirm="Email this invoice to <?= e($inv['customer_email']) ?>?">
      <?= CSRF::field() ?><input type="hidden" name="action" value="email">
      <button type="submit" class="btn btn-email">Email to customer</button>
    </form>
    <?php endif; ?>
    <button data-print class="btn btn-print">Print / Save PDF</button>
  </div>
  <div class="sheet"><?= $body ?></div>
</body>
</html>
