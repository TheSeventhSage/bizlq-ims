<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$totalProducts    = InventoryModel::totalProducts();
$totalInvValue    = InventoryModel::totalValue();
$todayRevenue     = SaleModel::todayRevenue();
$todayExpenses    = ExpenseModel::todayTotal();
$todayGrossProfit = SaleModel::todayGrossProfit();
$todayNetProfit   = $todayGrossProfit - $todayExpenses;
$lowStockItems    = InventoryModel::lowStockProducts();
// Business-day status and low/out-of-stock notices are now surfaced site-wide by
// the shared notification system (header bell + drawer + bottom banner) — see
// buildNotifications() and the layout. The low-stock detail grid below stays as a
// dashboard widget.

$salesTrend   = SaleModel::trend(30);
$expenseTrend = ExpenseModel::trend(30);

// Build 30-day date range for chart (fill gaps)
$dateRange = [];
for ($i = 29; $i >= 0; $i--) {
    $dateRange[] = date('Y-m-d', strtotime("-{$i} days"));
}
$salesByDate   = array_column($salesTrend,   'revenue',  'date');
$profitByDate  = array_column($salesTrend,   'gross_profit', 'date');
$expenseByDate = array_column($expenseTrend, 'amount',   'date');

$chartLabels  = json_encode(array_map(fn($d) => date('d M', strtotime($d)), $dateRange));
$chartSales   = json_encode(array_map(fn($d) => (float)($salesByDate[$d]   ?? 0), $dateRange));
$chartProfit  = json_encode(array_map(fn($d) => (float)($profitByDate[$d]  ?? 0), $dateRange));
$chartExpense = json_encode(array_map(fn($d) => (float)($expenseByDate[$d] ?? 0), $dateRange));

ob_start(); ?>

<!-- KPI Cards -->
<div class="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-4 mb-6">
  <?php
  $kpis = [
    ['label'=>'Total Products',   'value'=> number_format($totalProducts),          'icon'=>'package', 'color'=>'blue',   'prefix'=>''],
    ['label'=>'Inventory Value',  'value'=> number_format($totalInvValue,2),         'icon'=>'layers',  'color'=>'indigo', 'prefix'=>CURRENCY_SYMBOL],
    ['label'=>"Today's Revenue",  'value'=> number_format($todayRevenue,2),           'icon'=>'trending','color'=>'green',  'prefix'=>CURRENCY_SYMBOL],
    ['label'=>"Today's Expenses", 'value'=> number_format($todayExpenses,2),          'icon'=>'receipt', 'color'=>'orange', 'prefix'=>CURRENCY_SYMBOL],
    ['label'=>'Gross Profit',     'value'=> number_format($todayGrossProfit,2),       'icon'=>'chart',   'color'=>'teal',   'prefix'=>CURRENCY_SYMBOL],
    ['label'=>'Net Profit',       'value'=> number_format($todayNetProfit,2),         'icon'=>'trending','color'=> $todayNetProfit >= 0 ? 'emerald':'red', 'prefix'=>CURRENCY_SYMBOL],
  ];
  $colorMap = [
    'blue'=>['bg'=>'bg-blue-50','icon'=>'bg-blue-100 text-blue-600','val'=>'text-blue-700'],
    'indigo'=>['bg'=>'bg-indigo-50','icon'=>'bg-indigo-100 text-indigo-600','val'=>'text-indigo-700'],
    'green'=>['bg'=>'bg-green-50','icon'=>'bg-green-100 text-green-600','val'=>'text-green-700'],
    'orange'=>['bg'=>'bg-orange-50','icon'=>'bg-orange-100 text-orange-600','val'=>'text-orange-700'],
    'teal'=>['bg'=>'bg-teal-50','icon'=>'bg-teal-100 text-teal-600','val'=>'text-teal-700'],
    'emerald'=>['bg'=>'bg-emerald-50','icon'=>'bg-emerald-100 text-emerald-600','val'=>'text-emerald-700'],
    'red'=>['bg'=>'bg-red-50','icon'=>'bg-red-100 text-red-600','val'=>'text-red-700'],
  ];
  foreach ($kpis as $kpi):
    $c = $colorMap[$kpi['color']];
  ?>
  <div class="bg-white rounded-xl p-4 border border-slate-100 shadow-sm">
    <p class="text-xs font-medium text-slate-500 mb-2"><?= $kpi['label'] ?></p>
    <p class="text-xl font-bold text-slate-900"><?= $kpi['prefix'] ?><?= $kpi['value'] ?></p>
  </div>
  <?php endforeach; ?>
</div>

<!-- Charts Row -->
<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
  <div class="lg:col-span-2 bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-700 mb-4">Sales & Expenses — Last 30 Days</h2>
    <canvas id="chartMain" height="120"></canvas>
  </div>
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-700 mb-4">Gross Profit Trend</h2>
    <canvas id="chartProfit" height="120"></canvas>
  </div>
</div>

<!-- Low Stock Alerts -->
<?php if ($lowStockItems): ?>
<div class="bg-amber-50 border border-amber-200 rounded-xl p-5">
  <h2 class="text-sm font-semibold text-amber-800 mb-3 flex items-center gap-2">
    ⚠ Low Stock Alert (<?= count($lowStockItems) ?> product<?= count($lowStockItems) > 1 ? 's' : '' ?>)
  </h2>
  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
    <?php foreach ($lowStockItems as $item): ?>
    <div class="flex items-center justify-between bg-white rounded-lg px-3 py-2 border border-amber-100">
      <span class="text-sm font-medium text-slate-800"><?= e($item['name']) ?></span>
      <span class="text-sm font-bold <?= $item['quantity'] == 0 ? 'text-red-600' : 'text-amber-600' ?>">
        <?= number_format($item['quantity'], 0) ?> / <?= number_format($item['reorder_level'], 0) ?> <?= e($item['unit']) ?>
      </span>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php else: ?>
<div class="bg-green-50 border border-green-200 rounded-xl p-4 text-green-800 text-sm">
  ✓ All products are above their reorder levels.
</div>
<?php endif; ?>

<script>
const labels = <?= $chartLabels ?>;
const sales   = <?= $chartSales ?>;
const expense = <?= $chartExpense ?>;
const profit  = <?= $chartProfit ?>;

new Chart(document.getElementById('chartMain'), {
  type: 'bar',
  data: {
    labels,
    datasets: [
      { label: 'Revenue', data: sales,   backgroundColor: 'rgba(59,130,246,0.7)', borderRadius: 4 },
      { label: 'Expenses', data: expense, backgroundColor: 'rgba(251,146,60,0.7)', borderRadius: 4 },
    ]
  },
  options: { responsive:true, plugins:{ legend:{ position:'bottom' } },
             scales:{ y:{ beginAtZero:true, ticks:{ callback: v=>'₦'+v.toLocaleString() } } } }
});

new Chart(document.getElementById('chartProfit'), {
  type: 'line',
  data: {
    labels,
    datasets: [{ label:'Gross Profit', data: profit, borderColor:'#10b981', backgroundColor:'rgba(16,185,129,0.1)', fill:true, tension:0.4 }]
  },
  options: { responsive:true, plugins:{ legend:{ position:'bottom' } },
             scales:{ y:{ beginAtZero:true, ticks:{ callback: v=>'₦'+v.toLocaleString() } } } }
});
</script>

<?php
$content = ob_get_clean();
renderView('_dummy', ['pageTitle' => 'Dashboard', 'content' => $content]);

