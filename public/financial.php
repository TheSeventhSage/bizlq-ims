<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

// CSV Export
if (isset($_GET['export'])) {
    $from = Sanitize::date($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
    $to   = Sanitize::date($_GET['to']   ?? date('Y-m-d'))  ?? date('Y-m-d');
    $csv  = FinancialModel::exportCsv($from, $to);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="pnl_' . $from . '_' . $to . '.csv"');
    echo $csv;
    exit;
}

$from    = Sanitize::date($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
$to      = Sanitize::date($_GET['to']   ?? date('Y-m-d'))  ?? date('Y-m-d');
$pnl     = FinancialModel::pnl($from, $to);
$dailyDate = Sanitize::date($_GET['daily'] ?? date('Y-m-d')) ?? date('Y-m-d');
$daily   = FinancialModel::dailySummary($dailyDate);
$canSales = Permission::can('sales.record') || Permission::can('sales.view_all');

ob_start(); ?>

<!-- Range filter -->
<form class="flex flex-wrap gap-3 mb-6 items-center" method="GET">
  <label class="text-sm font-medium text-slate-700">Period:</label>
  <input type="date" name="from" value="<?= $from ?>"
         class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <span class="text-slate-400">to</span>
  <input type="date" name="to" value="<?= $to ?>"
         class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <input type="hidden" name="daily" value="<?= $dailyDate ?>">
  <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm">Apply</button>
  <a href="?from=<?= $from ?>&to=<?= $to ?>&export=1"
     class="px-4 py-2 border border-slate-300 rounded-lg text-sm hover:bg-slate-50">⬇ Export CSV</a>
</form>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">

  <!-- P&L Summary -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-6">
    <h2 class="text-sm font-semibold text-slate-800 mb-4">Profit & Loss - <?= $from ?> to <?= $to ?></h2>
    <div class="space-y-2 text-sm">
      <div class="flex justify-between py-2 border-b border-slate-100">
        <span class="text-slate-600">Total Revenue</span>
        <strong class="text-green-700"><?= money($pnl['revenue']) ?></strong>
      </div>
      <div class="flex justify-between py-2 border-b border-slate-100">
        <span class="text-slate-600">Total COGS</span>
        <span class="text-red-600">(<?= money($pnl['cogs']) ?>)</span>
      </div>
      <div class="flex justify-between py-2 border-b border-slate-200 font-semibold">
        <span>Gross Profit</span>
        <span class="<?= $pnl['grossProfit'] >= 0 ? 'text-green-700' : 'text-red-600' ?>">
          <?= money($pnl['grossProfit']) ?>
        </span>
      </div>

      <?php if ($pnl['expenses']): ?>
      <div class="pt-2">
        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider mb-2">Expenses</p>
        <?php foreach ($pnl['expenses'] as $e): ?>
        <div class="flex justify-between py-1.5">
          <span class="text-slate-600"><?= e(ExpenseModel::label((string)$e['category'])) ?></span>
          <span class="text-orange-700">(<?= money($e['total']) ?>)</span>
        </div>
        <?php endforeach; ?>
        <div class="flex justify-between py-2 border-t border-slate-100 font-medium">
          <span>Total Expenses</span>
          <span class="text-orange-700">(<?= money($pnl['totalExpenses']) ?>)</span>
        </div>
      </div>
      <?php endif; ?>

      <div class="flex justify-between py-3 bg-slate-50 rounded-lg px-3 mt-2 font-bold text-base">
        <span>Net Profit</span>
        <span class="<?= $pnl['netProfit'] >= 0 ? 'text-green-700' : 'text-red-600' ?>">
          <?= money($pnl['netProfit']) ?>
        </span>
      </div>
    </div>
  </div>

  <div id="daily-summary" class="bg-white rounded-xl border border-slate-100 shadow-sm p-6 scroll-mt-4">
    <div class="flex items-center justify-between mb-4">
      <h2 class="text-sm font-semibold text-slate-800">Daily Summary</h2>
      <form method="GET" class="flex gap-2">
        <input type="hidden" name="from" value="<?= $from ?>">
        <input type="hidden" name="to" value="<?= $to ?>">
        <input type="date" name="daily" value="<?= $dailyDate ?>" max="<?= date('Y-m-d') ?>"
               class="px-2 py-1 border border-slate-300 rounded text-xs" data-autosubmit>
      </form>
    </div>
    <div class="grid grid-cols-2 gap-3 mb-4 text-sm">
      <div class="bg-green-50 rounded-lg p-3 text-center">
        <p class="text-xs text-green-600 mb-1">Revenue</p>
        <p class="font-bold text-green-800"><?= money($daily['revenue']) ?></p>
      </div>
      <div class="bg-orange-50 rounded-lg p-3 text-center">
        <p class="text-xs text-orange-600 mb-1">Expenses</p>
        <p class="font-bold text-orange-800"><?= money($daily['totalExp']) ?></p>
      </div>
    </div>
    <div class="text-xs text-slate-500 font-semibold uppercase tracking-wider mb-2">Sales (<?= count($daily['sales']) ?>)</div>
    <?php if (empty($daily['sales'])): ?>
    <p class="text-xs text-slate-400">No sales on this date.</p>
    <?php else: foreach ($daily['sales'] as $s): ?>
    <div class="flex justify-between py-1.5 text-sm border-b border-slate-50">
      <span class="text-slate-600"><?php if ($canSales): ?><a class="inline-block py-2 text-primary-strong font-semibold hover:underline" href="<?= BASE_URL ?>/sales.php?<?= e(http_build_query(['action' => 'view', 'id' => (int)$s['id'], 'back' => 'financial', 'daily' => $dailyDate, 'from' => $from, 'to' => $to])) ?>">Sale #<?= (int)$s['id'] ?></a><?php else: ?>Sale #<?= (int)$s['id'] ?><?php endif; ?>
        <?php if ($s['status']==='cancelled'): ?><span class="text-red-400 text-xs">(void)</span><?php endif; ?>
      </span>
      <span class="<?= $s['status']==='cancelled'?'line-through text-slate-400':'' ?>"><?= money($s['revenue']) ?></span>
    </div>
    <?php endforeach; endif; ?>

    <?php if ($daily['expenses']): ?>
    <div class="text-xs text-slate-500 font-semibold uppercase tracking-wider mb-2 mt-3">Expenses</div>
    <?php foreach ($daily['expenses'] as $e): ?>
    <div class="flex justify-between py-1.5 text-sm border-b border-slate-50">
      <span class="text-slate-600"><?= e(ExpenseModel::label((string)$e['category'])) ?></span>
      <span class="text-orange-700"><?= money($e['amount']) ?></span>
    </div>
    <?php endforeach; ?>
    <?php endif; ?>
  </div>

</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Financial', 'content' => $content]);
