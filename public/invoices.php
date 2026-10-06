<?php
/** Invoices & receivables (FR-CUST-03/04/06). Enterprise; requires 'customers.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Invoicing is an Enterprise feature.'); redirect('index.php'); }
Permission::require('customers.manage');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    if (($_POST['action'] ?? '') === 'payment') {
        $invId = (int)($_POST['invoice_id'] ?? 0);
        [$ok, $e] = InvoiceModel::recordPayment(
            $invId,
            Sanitize::money($_POST['amount'] ?? 0),
            $_POST['method'] ?? 'cash',
            Sanitize::string($_POST['reference'] ?? '', 120),
            Sanitize::string($_POST['note'] ?? '', 255),
            Sanitize::date($_POST['paid_on'] ?? '') ?: null
        );
        $ok ? Flash::success('Payment recorded.') : Flash::error($e);
        redirect('invoices.php?action=view&id=' . $invId);
    }
    redirect('invoices.php');
}

// ── Detail view ───────────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'view' && isset($_GET['id'])) {
    $inv = InvoiceModel::find((int)$_GET['id']);
    if (!$inv) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }
    $lines       = $inv['sale_id'] ? SaleModel::items((int)$inv['sale_id']) : [];
    $payments    = InvoiceModel::payments((int)$inv['id']);
    $outstanding = (int)$inv['total'] - (int)$inv['amount_paid'];
    $canPay      = in_array($inv['status'], ['unpaid', 'partial'], true);

    ob_start(); ?>
    <a href="<?= BASE_URL ?>/invoices.php" class="text-sm text-indigo-600 hover:underline mb-4 inline-block">← Back to Invoices</a>
    <div class="max-w-3xl mx-auto" x-data="{ payOpen:false }">
      <div class="flex items-start justify-between mb-5">
        <div>
          <h1 class="text-lg font-semibold text-slate-900"><?= e($inv['invoice_number']) ?></h1>
          <p class="text-sm text-slate-500">
            <a href="<?= BASE_URL ?>/customers.php?action=view&id=<?= $inv['customer_id'] ?>" class="text-indigo-600 hover:underline"><?= e($inv['customer_name']) ?></a>
            · <?= e($inv['invoice_date']) ?><?= $inv['due_date'] ? ' · due ' . e($inv['due_date']) : '' ?>
          </p>
        </div>
        <div class="flex items-center gap-2">
          <?= invoiceBadge($inv['status']) ?>
          <a href="<?= BASE_URL ?>/invoice_print.php?id=<?= $inv['id'] ?>" target="_blank" class="px-3 py-1.5 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-xs font-semibold">Print / PDF</a>
          <?php if ($canPay): ?><button @click="payOpen=!payOpen" class="px-3 py-1.5 bg-green-600 hover:bg-green-700 text-white rounded-lg text-xs font-semibold">Record payment</button><?php endif; ?>
        </div>
      </div>

      <div class="grid sm:grid-cols-3 gap-3 mb-5">
        <div class="bg-white rounded-xl border border-slate-200 p-4"><div class="text-xs text-slate-500">Total</div><div class="text-lg font-bold text-slate-900"><?= money($inv['total']) ?></div></div>
        <div class="bg-white rounded-xl border border-slate-200 p-4"><div class="text-xs text-slate-500">Paid</div><div class="text-lg font-bold text-green-700"><?= money($inv['amount_paid']) ?></div></div>
        <div class="bg-white rounded-xl border border-slate-200 p-4"><div class="text-xs text-slate-500">Outstanding</div><div class="text-lg font-bold <?= $outstanding > 0 ? 'text-red-600' : 'text-slate-900' ?>"><?= money($outstanding) ?></div></div>
      </div>

      <?php if ($canPay): ?>
      <div x-show="payOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
        <form method="POST" class="grid sm:grid-cols-5 gap-3 items-end">
          <?= CSRF::field() ?><input type="hidden" name="action" value="payment"><input type="hidden" name="invoice_id" value="<?= $inv['id'] ?>">
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Amount *</label><input type="number" name="amount" step="0.01" min="0.01" max="<?= Money::input($outstanding) ?>" value="<?= Money::input($outstanding) ?>" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Method</label>
            <select name="method" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white"><option value="cash">Cash</option><option value="transfer">Transfer</option><option value="card">Card</option><option value="other">Other</option></select></div>
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Date</label><input type="date" name="paid_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Reference</label><input name="reference" maxlength="120" placeholder="Optional" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
          <button type="submit" class="px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-semibold">Apply</button>
        </form>
      </div>
      <?php endif; ?>

      <?php if ($lines): ?>
      <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-4">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200"><tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Item</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Qty</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Unit price</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Amount</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($lines as $l): ?>
            <tr><td class="px-4 py-3"><?= e($l['product_name']) ?></td>
              <td class="px-4 py-3 text-right font-mono"><?= number_format($l['quantity'], 2) ?></td>
              <td class="px-4 py-3 text-right"><?= money($l['unit_price']) ?></td>
              <td class="px-4 py-3 text-right font-medium"><?= money($l['line_revenue']) ?></td></tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>

      <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <div class="px-4 py-3 border-b border-slate-200 text-sm font-semibold text-slate-700">Payment history</div>
        <table class="w-full text-sm">
          <tbody class="divide-y divide-slate-100">
            <?php if (!$payments): ?>
            <tr><td class="px-4 py-6 text-center text-slate-400">No payments recorded.</td></tr>
            <?php else: foreach ($payments as $p): ?>
            <tr>
              <td class="px-4 py-3 text-slate-600"><?= e($p['paid_on']) ?></td>
              <td class="px-4 py-3 text-slate-600"><?= ucfirst($p['method']) ?><?= $p['reference'] ? ' · ' . e($p['reference']) : '' ?></td>
              <td class="px-4 py-3 text-right font-medium text-green-700"><?= money($p['amount']) ?></td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    renderView('', ['pageTitle' => $inv['invoice_number'], 'content' => ob_get_clean()]);
    exit;
}

// ── Aged receivables report ───────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'aged') {
    $aged = CustomerModel::agedReceivables();
    ob_start(); ?>
    <a href="<?= BASE_URL ?>/invoices.php" class="text-sm text-indigo-600 hover:underline mb-4 inline-block">← Back to Invoices</a>
    <div class="max-w-5xl mx-auto">
      <h1 class="text-lg font-semibold text-slate-900 mb-1">Aged receivables</h1>
      <p class="text-sm text-slate-500 mb-5">Outstanding balances bucketed by days past due.</p>
      <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200"><tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Customer</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Current</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">1–30</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">31–60</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">61–90</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">90+</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Total</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100">
            <?php if (!$aged['by_customer']): ?>
            <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">No outstanding receivables. 🎉</td></tr>
            <?php else: foreach ($aged['by_customer'] as $row): ?>
            <tr>
              <td class="px-4 py-3 font-medium text-slate-900"><?= e($row['name']) ?></td>
              <td class="px-4 py-3 text-right"><?= $row['current'] ? money($row['current']) : '-' ?></td>
              <td class="px-4 py-3 text-right"><?= $row['d30'] ? money($row['d30']) : '-' ?></td>
              <td class="px-4 py-3 text-right"><?= $row['d60'] ? money($row['d60']) : '-' ?></td>
              <td class="px-4 py-3 text-right <?= $row['d90'] ? 'text-amber-700' : '' ?>"><?= $row['d90'] ? money($row['d90']) : '-' ?></td>
              <td class="px-4 py-3 text-right <?= $row['d90plus'] ? 'text-red-600 font-medium' : '' ?>"><?= $row['d90plus'] ? money($row['d90plus']) : '-' ?></td>
              <td class="px-4 py-3 text-right font-semibold"><?= money($row['total']) ?></td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
          <?php if ($aged['by_customer']): $t = $aged['totals']; ?>
          <tfoot class="border-t border-slate-200 bg-slate-50 font-semibold">
            <tr>
              <td class="px-4 py-3">All customers</td>
              <td class="px-4 py-3 text-right"><?= money($t['current']) ?></td>
              <td class="px-4 py-3 text-right"><?= money($t['d30']) ?></td>
              <td class="px-4 py-3 text-right"><?= money($t['d60']) ?></td>
              <td class="px-4 py-3 text-right"><?= money($t['d90']) ?></td>
              <td class="px-4 py-3 text-right"><?= money($t['d90plus']) ?></td>
              <td class="px-4 py-3 text-right"><?= money($t['total']) ?></td>
            </tr>
          </tfoot>
          <?php endif; ?>
        </table>
      </div>
    </div>
    <?php
    renderView('', ['pageTitle' => 'Aged Receivables', 'content' => ob_get_clean()]);
    exit;
}

// ── List ──────────────────────────────────────────────────────────────────────
$page    = max(1, (int)($_GET['page'] ?? 1));
$filters = ['status' => $_GET['status'] ?? '', 'open' => isset($_GET['open']) ? 1 : 0];
$result  = InvoiceModel::all($filters, $page);
$outTotal = InvoiceModel::totalOutstanding();
$baseUrl = BASE_URL . '/invoices.php?' . http_build_query(array_filter(['status' => $filters['status'], 'open' => $filters['open']]));

ob_start(); ?>
<div class="max-w-5xl mx-auto">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Invoices &amp; receivables</h1><p class="text-sm text-slate-500">Total outstanding: <span class="font-semibold <?= $outTotal > 0 ? 'text-red-600' : 'text-slate-700' ?>"><?= money($outTotal) ?></span></p></div>
    <div class="flex gap-2">
      <a href="?action=aged" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">Aged report</a>
      <a href="<?= BASE_URL ?>/customers.php" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">Customers</a>
    </div>
  </div>

  <div class="flex gap-2 mb-4">
    <a href="?" class="px-3 py-1.5 rounded-lg text-sm font-medium <?= !$filters['status'] && !$filters['open'] ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-600' ?>">All</a>
    <a href="?open=1" class="px-3 py-1.5 rounded-lg text-sm font-medium <?= $filters['open'] ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-600' ?>">Open</a>
    <a href="?status=paid" class="px-3 py-1.5 rounded-lg text-sm font-medium <?= $filters['status'] === 'paid' ? 'bg-indigo-600 text-white' : 'bg-white border border-slate-200 text-slate-600' ?>">Paid</a>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Invoice</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Customer</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Total</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Outstanding</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$result['data']): ?>
        <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No invoices found.</td></tr>
        <?php else: foreach ($result['data'] as $i): ?>
        <tr class="<?= $i['status'] === 'void' ? 'opacity-60' : '' ?>">
          <td class="px-4 py-3"><a href="?action=view&id=<?= $i['id'] ?>" class="font-mono font-medium text-indigo-600 hover:underline"><?= e($i['invoice_number']) ?></a></td>
          <td class="px-4 py-3 text-slate-700"><?= e($i['customer_name']) ?></td>
          <td class="px-4 py-3 text-slate-500"><?= e($i['invoice_date']) ?></td>
          <td class="px-4 py-3 text-right"><?= money($i['total']) ?></td>
          <td class="px-4 py-3 text-right font-medium <?= (float)$i['outstanding'] > 0 ? 'text-red-600' : 'text-slate-400' ?>"><?= money($i['outstanding']) ?></td>
          <td class="px-4 py-3"><?= invoiceBadge($i['status']) ?></td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
    <?php if ($result['pagination']['totalPages'] > 1): ?>
    <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($result['pagination'], $baseUrl) ?></div>
    <?php endif; ?>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Invoices', 'content' => ob_get_clean()]);
