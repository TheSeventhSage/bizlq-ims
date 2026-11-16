<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $postAction = $_POST['action'] ?? '';
    $id         = Sanitize::int($_POST['id'] ?? 0);

    if (in_array($postAction, ['create', 'update'])) {
        $cat    = Sanitize::string($_POST['category'] ?? '', 50);
        $amount = Sanitize::money($_POST['amount'] ?? 0);
        $date   = Sanitize::date($_POST['expense_date'] ?? date('Y-m-d')) ?? date('Y-m-d');
        $desc   = Sanitize::string($_POST['description'] ?? '');

        if (!in_array($cat, ExpenseModel::CATEGORIES)) { Flash::error('Invalid category.'); redirect('expenses.php'); }
        if ($amount <= 0) { Flash::error('Amount must be greater than 0.'); redirect('expenses.php'); }

        // F1: an attached receipt image is optional; a bad/missing upload never blocks
        // recording the expense itself (same tolerance as the product image upload).
        $receiptPath    = null;
        $receiptFailed  = false;
        if (!empty($_FILES['receipt']['name'])) {
            $receiptPath   = ExpenseModel::uploadReceipt($_FILES['receipt']);
            $receiptFailed = $receiptPath === null;
        }

        if ($postAction === 'create') {
            $paidFrom = ($_POST['paid_from'] ?? 'drawer') === 'bank' ? 'bank' : 'drawer';
            $locId = Tier::feature('locations') && !empty($_POST['location_id']) && LocationModel::find((int)$_POST['location_id']) ? (int)$_POST['location_id'] : null;
            ExpenseModel::create($cat, $amount, $date, $desc, $receiptPath, $paidFrom, $locId);
            $msg = 'Expense recorded.';
        } else {
            ExpenseModel::update($id, $cat, $amount, $date, $desc, $receiptPath);
            $msg = 'Expense updated.';
        }
        // Flash holds a single message, so a receipt failure (non-fatal) takes priority
        // over the success message -- otherwise it would silently overwrite unseen.
        $receiptFailed
            ? Flash::error("{$msg} Receipt upload failed (use JPG/PNG/WEBP under 2MB) - saved without it.")
            : Flash::success($msg);
        redirect('expenses.php');
    }

    if ($postAction === 'delete') {
        ExpenseModel::delete($id);
        Flash::success('Expense deleted.');
        redirect('expenses.php');
    }
}

$page    = max(1,(int)($_GET['page']??1));
$filters = [
    'from'     => Sanitize::date($_GET['from'] ?? '') ?? '',
    'to'       => Sanitize::date($_GET['to']   ?? '') ?? '',
    'category' => $_GET['category'] ?? '',
];
$result   = ExpenseModel::all($filters, $page);
$expenses = $result['data'];
$pg       = $result['pagination'];
$editId   = (int)($_GET['edit'] ?? 0);
$editExp  = $editId ? ExpenseModel::find($editId) : null;
if ($editId && !$editExp) {
    http_response_code(404);
    require VIEW_PATH . '/errors/404.php';
    exit;
}
$summary  = !empty($filters['from']) && !empty($filters['to'])
            ? ExpenseModel::summaryByCategory($filters['from'], $filters['to']) : [];
$baseUrl  = BASE_URL . '/expenses.php?' . http_build_query(array_filter($filters));

ob_start(); ?>
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

  <!-- Form -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-4"><?= $editExp ? 'Edit Expense' : 'Record Expense' ?></h2>
    <form method="POST" enctype="multipart/form-data" class="space-y-4">
      <?= CSRF::field() ?>
      <input type="hidden" name="action" value="<?= $editExp ? 'update' : 'create' ?>">
      <?php if ($editExp): ?><input type="hidden" name="id" value="<?= $editExp['id'] ?>"><?php endif; ?>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1" for="paid_from">Paid from</label>
        <select id="paid_from" name="paid_from" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <option value="drawer">Cash drawer</option><option value="bank">Bank or transfer</option>
        </select>
      </div>
      <?php if (Tier::feature('locations')): ?>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1" for="exp_loc">Location</label>
        <select id="exp_loc" name="location_id" class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <?php foreach (LocationModel::all(null, true) as $loc): ?><option value="<?= (int)$loc['id'] ?>"><?= e($loc['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Category *</label>
        <select name="category" required class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
          <?php foreach (ExpenseModel::CATEGORIES as $cat): ?>
          <option value="<?= $cat ?>" <?= ($editExp['category'] ?? '') === $cat ? 'selected' : '' ?>><?= e(ExpenseModel::label($cat)) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Amount (<?= CURRENCY_SYMBOL ?>) *</label>
        <input type="number" name="amount" step="0.01" min="0.01" required
               value="<?= isset($editExp['amount']) ? Money::input((int)$editExp['amount']) : '' ?>"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Date</label>
        <input type="date" name="expense_date" max="<?= date('Y-m-d') ?>"
               value="<?= $editExp['expense_date'] ?? date('Y-m-d') ?>"
               class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm">
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Description</label>
        <textarea name="description" rows="2" maxlength="1000"
                  class="w-full px-3 py-2 border border-slate-300 rounded-lg text-sm"><?= e($editExp['description'] ?? '') ?></textarea>
      </div>
      <div>
        <label class="block text-xs font-medium text-slate-700 mb-1">Receipt <span class="text-slate-400 font-normal">(optional)</span></label>
        <?php if (!empty($editExp['receipt_path'])): ?>
        <a href="<?= BASE_URL ?>/<?= e($editExp['receipt_path']) ?>" target="_blank" rel="noopener" class="block mb-2">
          <img src="<?= BASE_URL ?>/<?= e($editExp['receipt_path']) ?>" class="h-16 rounded-lg border border-slate-200">
        </a>
        <p class="text-xs text-slate-400 mb-2">Upload a new file to replace the receipt above.</p>
        <?php endif; ?>
        <input type="file" name="receipt" accept=".jpg,.jpeg,.png,.webp" class="text-sm text-slate-600">
      </div>
      <div class="flex gap-2">
        <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-medium">
          <?= $editExp ? 'Update' : 'Save' ?>
        </button>
        <?php if ($editExp): ?>
        <a href="<?= BASE_URL ?>/expenses.php" class="px-4 py-2 border border-slate-300 rounded-lg text-sm hover:bg-slate-50">Cancel</a>
        <?php endif; ?>
      </div>
    </form>

    <?php if ($summary): ?>
    <div class="mt-6 pt-4 border-t border-slate-100">
      <h3 class="text-xs font-semibold text-slate-600 mb-3">Summary by Category</h3>
      <?php foreach ($summary as $s): ?>
      <div class="flex justify-between text-sm py-1 border-b border-slate-50">
        <span class="text-slate-600"><?= e(ExpenseModel::label((string)$s['category'])) ?></span>
        <span class="font-medium"><?= money($s['total']) ?></span>
      </div>
      <?php endforeach; ?>
      <div class="flex justify-between text-sm pt-2 font-bold">
        <span>Total</span>
        <span><?= money(array_sum(array_column($summary, 'total'))) ?></span>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <!-- List -->
  <div class="lg:col-span-2">
    <!-- Filters -->
    <form class="flex flex-wrap gap-2 mb-4" method="GET">
      <input type="date" name="from" value="<?= $filters['from'] ?>"
             class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
      <input type="date" name="to" value="<?= $filters['to'] ?>"
             class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
      <select name="category" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
        <option value="">All Categories</option>
        <?php foreach (ExpenseModel::CATEGORIES as $cat): ?>
        <option value="<?= $cat ?>" <?= $filters['category']===$cat?'selected':''?>><?= e(ExpenseModel::label($cat)) ?></option>
        <?php endforeach; ?>
      </select>
      <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 rounded-lg text-sm">Filter</button>
    </form>

    <div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Amount</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Description</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Receipt</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Recorded by</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php if (empty($expenses)): ?>
          <tr><td colspan="7" class="px-4 py-10 text-center text-slate-400">No expenses found.</td></tr>
          <?php else: foreach ($expenses as $exp): ?>
          <tr class="hover:bg-slate-50">
            <td class="px-4 py-3 text-slate-600"><?= $exp['expense_date'] ?></td>
            <td class="px-4 py-3">
              <span class="px-2 py-0.5 bg-orange-100 text-orange-700 rounded text-xs font-medium"><?= e(ExpenseModel::label((string)$exp['category'])) ?></span>
            </td>
            <td class="px-4 py-3 text-right font-medium text-red-700"><?= money($exp['amount']) ?></td>
            <td class="px-4 py-3 text-slate-500 text-xs"><?= e(mb_strimwidth($exp['description'] ?? '', 0, 50, '…')) ?></td>
            <td class="px-4 py-3">
              <?php if (!empty($exp['receipt_path'])): ?>
              <a href="<?= BASE_URL ?>/<?= e($exp['receipt_path']) ?>" target="_blank" rel="noopener">
                <img src="<?= BASE_URL ?>/<?= e($exp['receipt_path']) ?>" class="w-10 h-10 object-cover rounded-lg border border-slate-200">
              </a>
              <?php else: ?><span class="text-slate-300 text-xs">-</span><?php endif; ?>
            </td>
            <td class="px-4 py-3 text-slate-500 text-xs"><?= $exp['created_by_username'] ? e($exp['created_by_username']) : '<span class="text-slate-300">-</span>' ?></td>
            <td class="px-4 py-3 text-right">
              <a href="?edit=<?= $exp['id'] ?>" class="text-blue-600 hover:underline text-xs mr-3">Edit</a>
              <form method="POST" class="inline" data-confirm="Delete this expense?">
                <?= CSRF::field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $exp['id'] ?>">
                <button class="text-red-500 hover:underline text-xs">Delete</button>
              </form>
            </td>
          </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
      <?php if ($pg['totalPages'] > 1): ?>
      <div class="px-4 py-3 border-t"><?= paginationHtml($pg, $baseUrl) ?></div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Expenses', 'content' => $content]);
