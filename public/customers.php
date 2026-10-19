<?php
/** Customers - customer master + receivables (FR-CUST-01/03/04). Enterprise; 'customers.manage'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Customers are an Enterprise feature.'); redirect('index.php'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $action = $_POST['action'] ?? '';

    if ($action === 'payment') {
        $cid = (int)($_POST['customer_id'] ?? 0);
        [$ok, $res] = InvoiceModel::recordCustomerPayment(
            $cid,
            Sanitize::money($_POST['amount'] ?? 0),
            $_POST['method'] ?? 'cash',
            Sanitize::string($_POST['reference'] ?? '', 120),
            Sanitize::string($_POST['note'] ?? '', 255),
            Sanitize::date($_POST['paid_on'] ?? '') ?: null
        );
        $ok ? Flash::success('Payment recorded.') : Flash::error($res);
        redirect('customers.php?action=view&id=' . $cid);
    }

    $data = [
        'name'         => Sanitize::string($_POST['name'] ?? '', 160),
        'email'        => Sanitize::string($_POST['email'] ?? '', 200),
        'phone'        => Sanitize::string($_POST['phone'] ?? '', 60),
        'address'      => Sanitize::string($_POST['address'] ?? '', 400),
        'credit_limit' => Sanitize::money($_POST['credit_limit'] ?? 0),
        'notes'        => Sanitize::string($_POST['notes'] ?? '', 500),
        'is_active'    => isset($_POST['is_active']) ? 1 : 0,
    ];
    if ($action === 'create')     { [$ok, $e] = CustomerModel::create($data); }
    elseif ($action === 'update') { [$ok, $e] = CustomerModel::update((int)$_POST['id'], $data); }
    elseif ($action === 'delete') { [$ok, $e] = CustomerModel::delete((int)$_POST['id']); }
    elseif ($action === 'erase')  { [$ok, $e] = CustomerModel::erase((int)$_POST['id']); }
    else { $ok = false; $e = 'Unknown action.'; }
    $ok ? Flash::success('Saved.') : Flash::error($e);
    redirect('customers.php');
}

// ── Detail view ───────────────────────────────────────────────────────────────
if (($_GET['action'] ?? '') === 'view' && isset($_GET['id'])) {
    $customer = CustomerModel::find((int)$_GET['id']);
    if (!$customer) { http_response_code(404); require VIEW_PATH . '/errors/404.php'; exit; }
    $balance  = CustomerModel::balance((int)$customer['id']);
    $invoices = InvoiceModel::forCustomer((int)$customer['id']);
    $hasOpen  = (bool)array_filter($invoices, fn($i) => in_array($i['status'], ['unpaid', 'partial'], true));

    ob_start(); ?>
    <a href="<?= BASE_URL ?>/customers.php" class="text-sm text-indigo-600 hover:underline mb-4 inline-block">← Back to Customers</a>
    <div class="max-w-4xl mx-auto" x-data="{ payOpen:false }">
      <div class="flex items-start justify-between mb-5">
        <div>
          <h1 class="text-lg font-semibold text-slate-900"><?= e($customer['name']) ?></h1>
          <p class="text-sm text-slate-500">
            <?= e($customer['email'] ?? '') ?><?= $customer['email'] && $customer['phone'] ? ' · ' : '' ?><?= e($customer['phone'] ?? '') ?>
          </p>
        </div>
        <?php if ($hasOpen): ?>
        <button @click="payOpen=!payOpen" class="px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-semibold">Record payment</button>
        <?php endif; ?>
      </div>

      <div class="grid sm:grid-cols-3 gap-3 mb-5">
        <div class="bg-white rounded-xl border border-slate-200 p-4">
          <div class="text-xs text-slate-500">Outstanding balance</div>
          <div class="text-xl font-bold <?= $balance > 0 ? 'text-red-600' : 'text-slate-900' ?>"><?= money($balance) ?></div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
          <div class="text-xs text-slate-500">Credit limit</div>
          <div class="text-xl font-bold text-slate-900"><?= (float)$customer['credit_limit'] > 0 ? money($customer['credit_limit']) : '-' ?></div>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 p-4">
          <div class="text-xs text-slate-500">Invoices</div>
          <div class="text-xl font-bold text-slate-900"><?= count($invoices) ?></div>
        </div>
      </div>

      <?php if ($hasOpen): ?>
      <div x-show="payOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
        <h3 class="text-sm font-semibold text-slate-700 mb-3">Record a payment (applied to oldest invoices first)</h3>
        <form method="POST" class="grid sm:grid-cols-5 gap-3 items-end">
          <?= CSRF::field() ?><input type="hidden" name="action" value="payment"><input type="hidden" name="customer_id" value="<?= $customer['id'] ?>">
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Amount *</label><input type="number" name="amount" step="0.01" min="0.01" max="<?= Money::input($balance) ?>" required class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Method</label>
            <select name="method" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm bg-white">
              <option value="cash">Cash</option><option value="transfer">Transfer</option><option value="card">Card</option><option value="other">Other</option>
            </select></div>
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Date</label><input type="date" name="paid_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
          <div><label class="block text-xs font-medium text-slate-600 mb-1">Reference</label><input name="reference" maxlength="120" placeholder="Optional" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
          <button type="submit" class="px-4 py-2 bg-green-600 hover:bg-green-700 text-white rounded-lg text-sm font-semibold">Apply</button>
        </form>
      </div>
      <?php endif; ?>

      <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200"><tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Invoice</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Due</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Total</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Outstanding</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
          </tr></thead>
          <tbody class="divide-y divide-slate-100">
            <?php if (!$invoices): ?>
            <tr><td colspan="6" class="px-4 py-10 text-center text-slate-400">No invoices yet.</td></tr>
            <?php else: foreach ($invoices as $i): ?>
            <tr class="<?= $i['status'] === 'void' ? 'opacity-60' : '' ?>">
              <td class="px-4 py-3"><a href="<?= BASE_URL ?>/invoices.php?action=view&id=<?= $i['id'] ?>" class="font-mono font-medium text-indigo-600 hover:underline"><?= e($i['invoice_number']) ?></a></td>
              <td class="px-4 py-3 text-slate-600"><?= e($i['invoice_date']) ?></td>
              <td class="px-4 py-3 text-slate-600"><?= e($i['due_date'] ?? '-') ?></td>
              <td class="px-4 py-3 text-right"><?= money($i['total']) ?></td>
              <td class="px-4 py-3 text-right font-medium"><?= money($i['outstanding']) ?></td>
              <td class="px-4 py-3"><?= invoiceBadge($i['status']) ?></td>
            </tr>
            <?php endforeach; endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php
    renderView('', ['pageTitle' => $customer['name'], 'content' => ob_get_clean()]);
    exit;
}

// ── List ──────────────────────────────────────────────────────────────────────
$customers = CustomerModel::all();
ob_start(); ?>
<div class="max-w-5xl mx-auto" x-data="{ addOpen:false, editing:null }">
  <div class="flex items-center justify-between mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">Customers</h1><p class="text-sm text-slate-500">Who you sell to - and who owes you.</p></div>
    <div class="flex gap-2">
      <a href="<?= BASE_URL ?>/invoices.php" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">Invoices &amp; receivables</a>
      <button @click="addOpen=!addOpen" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">+ Add customer</button>
    </div>
  </div>

  <div x-show="addOpen" x-cloak class="bg-white rounded-xl border border-slate-200 shadow-sm p-5 mb-4">
    <form method="POST" class="grid sm:grid-cols-3 gap-3 items-end">
      <?= CSRF::field() ?><input type="hidden" name="action" value="create">
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required maxlength="160" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Email</label><input type="email" name="email" maxlength="200" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Phone</label><input name="phone" maxlength="60" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Address</label><input name="address" maxlength="400" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
      <div><label class="block text-xs font-medium text-slate-600 mb-1">Credit limit (₦)</label><input type="number" name="credit_limit" step="0.01" min="0" value="0" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
      <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Create</button>
    </form>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200"><tr>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Customer</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Contact</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Balance</th>
        <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (!$customers): ?>
        <tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">No customers yet.</td></tr>
        <?php else: foreach ($customers as $c): ?>
        <tr>
          <td class="px-4 py-3"><a href="?action=view&id=<?= $c['id'] ?>" class="font-medium text-indigo-600 hover:underline"><?= e($c['name']) ?></a></td>
          <td class="px-4 py-3 text-slate-600"><?= e($c['phone'] ?? '') ?: e($c['email'] ?? '-') ?></td>
          <td class="px-4 py-3 text-right font-medium <?= (float)$c['balance'] > 0 ? 'text-red-600' : 'text-slate-500' ?>"><?= money($c['balance']) ?></td>
          <td class="px-4 py-3"><span class="inline-flex px-2 py-0.5 rounded text-xs font-medium <?= $c['is_active'] ? 'bg-green-100 text-green-700' : 'bg-slate-200 text-slate-600' ?>"><?= $c['is_active'] ? 'Active' : 'Inactive' ?></span></td>
          <td class="px-4 py-3 text-right">
            <button @click="editing = editing===<?= $c['id'] ?> ? null : <?= $c['id'] ?>" class="text-xs font-medium text-indigo-600 hover:text-indigo-700">Edit</button>
          </td>
        </tr>
        <tr x-show="editing===<?= $c['id'] ?>" x-cloak><td colspan="5" class="px-4 py-4 bg-slate-50">
          <form method="POST" class="grid sm:grid-cols-3 gap-3 items-end">
            <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $c['id'] ?>">
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Name *</label><input name="name" required value="<?= e($c['name']) ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Email</label><input name="email" value="<?= e($c['email'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Phone</label><input name="phone" value="<?= e($c['phone'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div class="sm:col-span-2"><label class="block text-xs font-medium text-slate-600 mb-1">Address</label><input name="address" value="<?= e($c['address'] ?? '') ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm"></div>
            <div><label class="block text-xs font-medium text-slate-600 mb-1">Credit limit (₦)</label><input type="number" name="credit_limit" step="0.01" min="0" value="<?= Money::input((int)$c['credit_limit']) ?>" class="w-full px-2 py-1.5 border border-slate-300 rounded text-sm text-right"></div>
            <label class="inline-flex items-center gap-2 text-sm text-slate-700 pb-1.5"><input type="checkbox" name="is_active" value="1" <?= $c['is_active'] ? 'checked' : '' ?> class="rounded border-slate-300 text-indigo-600"> Active</label>
            <div class="flex gap-2">
              <button type="submit" class="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Save</button>
            </div>
          </form>
          <?php if (empty($c['erased_at'])): ?>
          <form method="POST" class="mt-2" data-confirm="Erase the personal details of <?= e($c['name']) ?>? Their invoices and payments stay, with the name removed. This cannot be undone."><?= CSRF::field() ?><input type="hidden" name="action" value="erase"><input type="hidden" name="id" value="<?= (int)$c['id'] ?>"><button class="text-xs font-medium text-red-600 hover:text-red-700">Erase personal data</button></form>
          <?php endif; ?>
          <?php if ((float)$c['balance'] <= 0): ?>
          <form method="POST" class="mt-2" data-confirm="Delete <?= e(($c['name'])) ?>?"><?= CSRF::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $c['id'] ?>"><button class="text-xs font-medium text-red-600 hover:text-red-700">Delete customer</button></form>
          <?php endif; ?>
        </td></tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
</div>
<?php
renderView('', ['pageTitle' => 'Customers', 'content' => ob_get_clean()]);
