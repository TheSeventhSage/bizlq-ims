<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$gate = isset($_GET['gate']);
if (($gate || $_SERVER['REQUEST_METHOD'] === 'POST') && Ims\Modules\Day\Day::automatic(Tenant::id())) {
    Flash::success('Days now open and close by themselves at midnight. Count your stock here any time.');
    redirect('cycle_count.php');
}

// ─── DATA ENTRY (POST) ─────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    CSRF::require();
    $date   = date('Y-m-d');
    $counts = [];
    $notes  = [];
    foreach ($_POST['qty'] ?? [] as $pid => $qty) {
        $counts[(int)$pid] = is_string($qty) ? $qty : '';
        $reason = Sanitize::string($_POST['reason'][$pid] ?? '', 100);
        $notes[(int)$pid] = trim(($reason !== '' ? "[{$reason}] " : '') . Sanitize::string($_POST['custom_note'][$pid] ?? ''));
    }
    try {
        Ims\Modules\Day\Day::open(Tenant::id(), $date, $counts, $notes);
        AuditModel::log('day.open', 'business_day', null, null, ['date' => $date]);
        Flash::success('Business day opened successfully.');
        redirect('index.php');
    } catch (RuntimeException $e) {
        Flash::error($e->getMessage());
        redirect('opening_stock.php?gate=1');
    } catch (Exception $e) {
        Logger::error('Open day failed: ' . $e->getMessage());
        Flash::error('Failed to open the business day.');
        redirect('opening_stock.php?gate=1');
    }
}

// ─── GATE ─────────────────────────────────────────────────────────────────────
// Without ?gate=1 this page is a read-only history view (reached from the sidebar).
if (!$gate) {
    $date = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
    if ($date > date('Y-m-d')) $date = date('Y-m-d');
    $products = OpeningStockModel::getForDate($date);

    ob_start(); ?>
    <div class="flex flex-wrap gap-3 items-center mb-5">
      <form class="flex gap-2 items-center" method="GET">
        <label class="text-sm font-medium text-slate-700">Date:</label>
        <input type="date" name="date" value="<?= $date ?>" max="<?= date('Y-m-d') ?>"
               class="px-3 py-2 border border-slate-300 rounded-lg text-sm"
               data-autosubmit>
      </form>
      <span class="text-sm text-slate-500">Opening stock history for <strong><?= date('D, d M Y', strtotime($date)) ?></strong></span>
      <span class="ml-auto text-xs text-slate-400">Read-only · open a new day from the dashboard to record stock</span>
    </div>

    <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6">
      <?php if (empty($products)): ?>
      <p class="text-slate-400 text-sm py-6 text-center">No active products found.</p>
      <?php else: ?>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead class="bg-slate-50 border-b border-slate-200">
            <tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Unit</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Current Stock</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Opening Qty</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <?php foreach ($products as $p): ?>
            <tr class="<?= $p['recorded_quantity'] !== null ? 'bg-green-50' : '' ?>">
              <td class="px-4 py-3 font-medium text-slate-900"><?= e($p['name']) ?></td>
              <td class="px-4 py-3 text-slate-500"><?= e($p['unit']) ?></td>
              <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($p['current_quantity']) ?></td>
              <td class="px-4 py-3 text-right font-mono">
                <?= $p['recorded_quantity'] !== null ? fmt_qty($p['recorded_quantity']) : '-' ?>
              </td>
              <td class="px-4 py-3 text-slate-600"><?= e($p['notes'] ?? '') ?: '<span class="text-slate-300">-</span>' ?></td>
            </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    </div>
    <?php
    $content = ob_get_clean();
    renderView('', ['pageTitle' => 'Opening Stock', 'content' => $content]);
    exit;
}

// ─── GATED DATA ENTRY VIEW ──────────────────────────────────────────────────────
$date     = date('Y-m-d');
$products = OpeningStockModel::getForDate($date);
$reasons  = ['Unrecorded Sale', 'Spoilage / Damage', 'Internal Use', 'Counting Error'];
ob_start(); ?>

<div class="flex flex-wrap gap-3 items-center mb-5">
  <span class="text-sm text-slate-500">Opening a new business day for <strong><?= date('D, d M Y', strtotime($date)) ?></strong></span>
</div>

<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6">
  <form method="POST" class="space-y-1">
    <?= CSRF::field() ?>
    <input type="hidden" name="record_date" value="<?= $date ?>">

    <?php if (empty($products)): ?>
    <p class="text-slate-400 text-sm py-6 text-center">No active products found.</p>
    <?php else: ?>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="bg-slate-50 border-b border-slate-200">
          <tr>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Unit</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Current Stock</th>
            <th class="text-right px-4 py-3 font-medium text-slate-600">Opening Qty *</th>
            <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($products as $p):
            $prefill = fmt_qty($p['suggested_quantity'], false);
          ?>
          <tr data-pid="<?= $p['product_id'] ?>">
            <td class="px-4 py-3 font-medium text-slate-900"><?= e($p['name']) ?></td>
            <td class="px-4 py-3 text-slate-500"><?= e($p['unit']) ?></td>
            <td class="px-4 py-3 text-right font-mono"><?= fmt_qty($p['current_quantity']) ?></td>
            <td class="px-4 py-3 text-right">
              <input type="hidden" name="suggested[<?= $p['product_id'] ?>]" value="<?= $prefill ?>">
              <input type="number" name="qty[<?= $p['product_id'] ?>]" step="0.0001" min="0" placeholder="Not counted (<?= e($prefill) ?>)"
                     value="" data-original="<?= $prefill ?>"
                     class="opening-qty w-28 px-2 py-1 border border-slate-300 rounded text-sm text-right">
            </td>
            <td class="px-4 py-3">
              <input type="text" name="notes[<?= $p['product_id'] ?>]" maxlength="500"
                     placeholder="Optional note"
                     class="w-full px-2 py-1 border border-slate-300 rounded text-sm">
            </td>
          </tr>
          <tr class="reason-row hidden bg-amber-50" data-reason-for="<?= $p['product_id'] ?>">
            <td colspan="5" class="px-4 py-3">
              <div class="flex flex-wrap gap-3 items-start">
                <div>
                  <label class="block text-xs font-medium text-amber-800 mb-1">Reason for change *</label>
                  <select name="reason[<?= $p['product_id'] ?>]"
                          class="reason-select px-2 py-1 border border-amber-300 rounded text-sm bg-white">
                    <?php foreach ($reasons as $r): ?>
                    <option value="<?= e($r) ?>"><?= e($r) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
                <div class="flex-1 min-w-[14rem]">
                  <label class="block text-xs font-medium text-amber-800 mb-1">Explanation *</label>
                  <textarea name="custom_note[<?= $p['product_id'] ?>]" rows="1" maxlength="500"
                            placeholder="Describe why the opening quantity differs from the suggested value"
                            class="reason-note w-full px-2 py-1 border border-amber-300 rounded text-sm"></textarea>
                </div>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <div class="pt-4 border-t border-slate-100 flex gap-3">
      <button type="submit" class="px-5 py-2 bg-green-600 hover:bg-green-700 text-white font-medium rounded-lg text-sm">
        Open Business Day
      </button>
      <a href="<?= BASE_URL ?>/index.php" class="px-5 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 font-medium rounded-lg text-sm">
        Cancel
      </a>
    </div>
    <?php endif; ?>
  </form>
</div>

<script nonce="<?= csp_nonce() ?>">
// Reveal reason/note fields when an opening qty changes from its prefilled value.
document.querySelectorAll('.opening-qty').forEach(input => {
  const toggle = () => {
    const original = parseFloat(input.dataset.original);
    const current  = parseFloat(input.value);
    const row       = input.closest('tr');
    const reasonRow = row.nextElementSibling;
    if (!reasonRow || !reasonRow.classList.contains('reason-row')) return;
    const note = reasonRow.querySelector('.reason-note');

    const changed = !isNaN(current) && Math.abs(current - original) > 0.0001;
    if (changed) {
      reasonRow.classList.remove('hidden');
      note.required = true;
    } else {
      reasonRow.classList.add('hidden');
      note.required = false;
    }
  };
  input.addEventListener('input', toggle);
  input.addEventListener('change', toggle);
});
</script>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Open Business Day', 'content' => $content]);
