<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
Plan::requirePro(); // Pro-only analytics (FR-PLAN-02)

$tenantId = Tenant::id();

// ── Date range resolution ────────────────────────────────────────────────────────
$range = $_GET['range'] ?? 'last30';
switch ($range) {
    case 'last7':      $from = date('Y-m-d', strtotime('-6 days'));  $to = date('Y-m-d'); break;
    case 'last90':     $from = date('Y-m-d', strtotime('-89 days')); $to = date('Y-m-d'); break;
    case 'this_month': $from = date('Y-m-01');                       $to = date('Y-m-d'); break;
    case 'last_month': $from = date('Y-m-01', strtotime('first day of last month'));
                       $to   = date('Y-m-t', strtotime('last day of last month')); break;
    case 'custom':     $from = Sanitize::date($_GET['from'] ?? '') ?? date('Y-m-d', strtotime('-29 days'));
                       $to   = Sanitize::date($_GET['to'] ?? '')   ?? date('Y-m-d'); break;
    case 'last30':
    default:           $range = 'last30'; $from = date('Y-m-d', strtotime('-29 days')); $to = date('Y-m-d'); break;
}

// ── Section data ─────────────────────────────────────────────────────────────────
$performers = AnalyticsModel::performers($tenantId, $from, $to);
$top5       = array_slice($performers, 0, 5);
$lowest5    = AnalyticsModel::lowestPerformers($tenantId, $from, $to);
$top10      = array_slice($performers, 0, 10);
$deadStock  = AnalyticsModel::deadStock($tenantId, $from, $to);
$deadValue  = (int)array_sum(array_column($deadStock, 'tied_up_value'));
$categories = AnalyticsModel::categoryBreakdown($tenantId, $from, $to);

// Period-over-period comparison
$days      = (int)((strtotime($to) - strtotime($from)) / 86400) + 1;
$priorTo   = date('Y-m-d', strtotime($from) - 86400);
$priorFrom = date('Y-m-d', strtotime($priorTo) - ($days - 1) * 86400);
$cur       = FinancialModel::pnl($from, $to, $tenantId);
$prev      = FinancialModel::pnl($priorFrom, $priorTo, $tenantId);
$curExp    = $cur['totalExpenses'];  $prevExp = $prev['totalExpenses'];
$metrics = [
    ['Revenue',      $cur['revenue'],      $prev['revenue']],
    ['Cost of goods', $cur['cogs'],        $prev['cogs']],
    ['Gross Profit', $cur['grossProfit'],  $prev['grossProfit']],
    ['Expenses',     $curExp,              $prevExp],
    ['Net Profit',   $cur['netProfit'],    $prev['netProfit']],
];

$chartCatLabels = json_encode(array_column($categories, 'category'));
$chartCatData   = json_encode(array_map(fn($c) => ((int)$c['revenue']) / 100, $categories));  // chart axes are naira
$chartTopLabels = json_encode(array_column($top10, 'name'));
$chartTopData   = json_encode(array_map(fn($p) => ((int)$p['total_revenue']) / 100, $top10));

$ranges = ['last7'=>'Last 7 days','last30'=>'Last 30 days','last90'=>'Last 90 days','this_month'=>'This month','last_month'=>'Last month','custom'=>'Custom'];

ob_start(); ?>

<!-- Date range picker -->
<form method="GET" class="flex flex-wrap gap-2 mb-6 items-center bg-white rounded-xl border border-slate-100 shadow-sm p-4">
  <select name="range" class="px-3 py-2 border border-slate-300 rounded-lg text-sm" onchange="document.getElementById('customRange').style.display = this.value==='custom' ? 'flex' : 'none'">
    <?php foreach ($ranges as $k=>$label): ?>
    <option value="<?= $k ?>" <?= $range===$k?'selected':'' ?>><?= $label ?></option>
    <?php endforeach; ?>
  </select>
  <span id="customRange" class="flex gap-2 items-center" style="display:<?= $range==='custom'?'flex':'none' ?>">
    <input type="date" name="from" value="<?= e($from) ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <span class="text-slate-400 text-sm">to</span>
    <input type="date" name="to" value="<?= e($to) ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  </span>
  <button type="submit" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm">Apply</button>
  <span class="text-xs text-slate-400 ml-auto">Showing <?= e($from) ?> → <?= e($to) ?></span>
</form>

<!-- Section D: Period-over-period comparison -->
<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5 mb-6">
  <h2 class="text-sm font-semibold text-slate-800 mb-4">Period-over-Period <span class="text-slate-400 font-normal">(vs <?= e($priorFrom) ?> → <?= e($priorTo) ?>)</span></h2>
  <div class="grid grid-cols-2 lg:grid-cols-5 gap-4">
    <?php foreach ($metrics as [$label, $curV, $prevV]):
      $delta = $curV - $prevV;
      $pct   = $prevV != 0 ? round($delta / abs($prevV) * 100, 1) : ($curV != 0 ? 100 : 0);   // ratio of two kobo amounts, not money
      $up    = $delta >= 0;
    ?>
    <div class="border border-slate-100 rounded-lg p-3">
      <p class="text-xs font-medium text-slate-500 mb-1"><?= $label ?></p>
      <p class="text-base font-bold text-slate-900"><?= money($curV) ?></p>
      <p class="text-xs <?= $up ? 'text-green-600' : 'text-red-600' ?> mt-1">
        <?= $up ? '▲' : '▼' ?> <?= money(abs($delta)) ?> (<?= $up?'+':'-' ?><?= abs($pct) ?>%)
      </p>
      <p class="text-xs text-slate-400">prior: <?= money($prevV) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
  <!-- Section A: Top performers -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-4">Top 5 by Revenue</h2>
    <?php if (empty($top5)): ?><p class="text-sm text-slate-400">No sales in this period.</p><?php else: ?>
    <table class="w-full text-sm">
      <thead class="border-b border-slate-200"><tr>
        <th class="text-left py-2 font-medium text-slate-600">#</th>
        <th class="text-left py-2 font-medium text-slate-600">Product</th>
        <th class="text-right py-2 font-medium text-slate-600">Units</th>
        <th class="text-right py-2 font-medium text-slate-600">Revenue</th>
        <th class="text-right py-2 font-medium text-slate-600">Profit</th>
        <th class="text-right py-2 font-medium text-slate-600">Margin</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($top5 as $i=>$p): ?>
        <tr>
          <td class="py-2"><span class="px-2 py-0.5 bg-blue-100 text-blue-700 rounded text-xs font-bold"><?= $i+1 ?></span></td>
          <td class="py-2 font-medium text-slate-900"><?= e($p['name']) ?></td>
          <td class="py-2 text-right font-mono"><?= number_format((float)$p['total_units_sold'], 0) ?></td>
          <td class="py-2 text-right"><?= money($p['total_revenue']) ?></td>
          <td class="py-2 text-right text-green-700"><?= money($p['total_gross_profit']) ?></td>
          <td class="py-2 text-right"><?= number_format((float)$p['margin_pct'], 1) ?>%</td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

  <!-- Section A: Lowest performers (genuinely includes zero-sale products, not a mirror of Top 5 -
       see AnalyticsModel::lowestPerformers()) -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-4">Lowest Performers</h2>
    <?php if (empty($lowest5)): ?><p class="text-sm text-slate-400">No eligible products yet.</p><?php else: ?>
    <table class="w-full text-sm">
      <thead class="border-b border-slate-200"><tr>
        <th class="text-left py-2 font-medium text-slate-600">Product</th>
        <th class="text-right py-2 font-medium text-slate-600">Units</th>
        <th class="text-right py-2 font-medium text-slate-600">Revenue</th>
        <th class="text-right py-2 font-medium text-slate-600">Profit</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($lowest5 as $p): ?>
        <tr>
          <td class="py-2 font-medium text-slate-900"><?= e($p['name']) ?>
            <?php if ((float)$p['total_units_sold'] == 0): ?><span class="text-xs text-amber-600">(No sales in period)</span><?php endif; ?>
          </td>
          <td class="py-2 text-right font-mono"><?= number_format((float)$p['total_units_sold'], 0) ?></td>
          <td class="py-2 text-right"><?= money($p['total_revenue']) ?></td>
          <td class="py-2 text-right text-green-700"><?= money($p['total_gross_profit']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>

<!-- Section A chart: top 10 by revenue -->
<div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5 mb-6">
  <h2 class="text-sm font-semibold text-slate-800 mb-4">Top 10 Products by Revenue</h2>
  <canvas id="chartTop" height="100"></canvas>
</div>

<div class="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
  <!-- Section C: Category breakdown -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-4">Category Breakdown</h2>
    <?php if (empty($categories)): ?><p class="text-sm text-slate-400">No sales in this period.</p><?php else: ?>
    <table class="w-full text-sm mb-4">
      <thead class="border-b border-slate-200"><tr>
        <th class="text-left py-2 font-medium text-slate-600">Category</th>
        <th class="text-right py-2 font-medium text-slate-600">Revenue</th>
        <th class="text-right py-2 font-medium text-slate-600">Profit</th>
        <th class="text-right py-2 font-medium text-slate-600">Units</th>
      </tr></thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($categories as $c): ?>
        <tr>
          <td class="py-2 font-medium text-slate-900"><?= e($c['category']) ?></td>
          <td class="py-2 text-right"><?= money($c['revenue']) ?></td>
          <td class="py-2 text-right text-green-700"><?= money($c['gross_profit']) ?></td>
          <td class="py-2 text-right font-mono"><?= number_format((float)$c['units_sold'], 0) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <canvas id="chartCat" height="160"></canvas>
    <?php endif; ?>
  </div>

  <!-- Section B: Dead stock -->
  <div class="bg-white rounded-xl border border-slate-100 shadow-sm p-5">
    <h2 class="text-sm font-semibold text-slate-800 mb-1">Slow Movers / Dead Stock</h2>
    <p class="text-xs text-slate-500 mb-3">In stock but zero sales in this period.</p>
    <div class="bg-amber-50 border border-amber-200 rounded-lg px-4 py-3 mb-4">
      <p class="text-xs text-amber-700">Capital tied up in dead stock</p>
      <p class="text-lg font-bold text-amber-800"><?= money($deadValue) ?></p>
    </div>
    <?php if (empty($deadStock)): ?><p class="text-sm text-slate-400">No dead stock - every stocked product sold in this period.</p><?php else: ?>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead class="border-b border-slate-200"><tr>
          <th class="text-left py-2 font-medium text-slate-600">Product</th>
          <th class="text-left py-2 font-medium text-slate-600">Category</th>
          <th class="text-right py-2 font-medium text-slate-600">In Stock</th>
          <th class="text-right py-2 font-medium text-slate-600">Tied-Up</th>
        </tr></thead>
        <tbody class="divide-y divide-slate-100">
          <?php foreach ($deadStock as $d): ?>
          <tr>
            <td class="py-2 font-medium text-slate-900"><?= e($d['name']) ?></td>
            <td class="py-2 text-slate-500"><?= e($d['category']) ?></td>
            <td class="py-2 text-right font-mono"><?= number_format((float)$d['current_stock'], 0) ?> <?= e($d['unit']) ?></td>
            <td class="py-2 text-right font-medium"><?= money($d['tied_up_value']) ?></td>
          </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endif; ?>
  </div>
</div>

<script>
new Chart(document.getElementById('chartTop'), {
  type: 'bar',
  data: { labels: <?= $chartTopLabels ?>, datasets: [{ label:'Revenue', data: <?= $chartTopData ?>, backgroundColor:'rgba(59,130,246,0.7)', borderRadius:4 }] },
  options: { responsive:true, plugins:{ legend:{ display:false } }, scales:{ y:{ beginAtZero:true, ticks:{ callback:v=>'₦'+v.toLocaleString() } } } }
});
<?php if (!empty($categories)): ?>
new Chart(document.getElementById('chartCat'), {
  type: 'doughnut',
  data: { labels: <?= $chartCatLabels ?>, datasets: [{ data: <?= $chartCatData ?>,
    backgroundColor:['#3b82f6','#10b981','#f59e0b','#ef4444','#8b5cf6','#14b8a6','#ec4899','#64748b'] }] },
  options: { responsive:true, plugins:{ legend:{ position:'bottom' } } }
});
<?php endif; ?>
</script>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Analytics', 'content' => $content]);
