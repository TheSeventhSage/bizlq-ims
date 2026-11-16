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
// the shared notification system (header bell + drawer + bottom banner), see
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
$chartSales   = json_encode(array_map(fn($d) => ((int)($salesByDate[$d]   ?? 0)) / 100, $dateRange));  // chart axes are naira
// Profit, cost and stock value need financials.view (RV-01); not even in the page source.
$canMoney     = Permission::can('financials.view');
$chartProfit  = $canMoney ? json_encode(array_map(fn($d) => ((int)($profitByDate[$d]  ?? 0)) / 100, $dateRange)) : '[]';
$chartExpense = json_encode(array_map(fn($d) => ((int)($expenseByDate[$d] ?? 0)) / 100, $dateRange));

$hour  = (int)date('G');
$greet = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');
$uname = Auth::user()['username'] ?? '';

// Opens the Customers app; it signs in through this session.
$crmBtn = '';
if (class_exists('Crm') && Crm::tenantEnabled() && Crm::crmUrl() && Permission::can('crm.view')) {
  $crmBtn = ui_btn('Open Customers', ['href' => Crm::crmUrl() . '/index.php', 'variant' => 'secondary', 'icon' => 'users', 'iconRight' => 'external']);
}

ob_start(); ?>

<?= ui_page_header($greet . ($uname !== '' ? ', ' . $uname : ''), [
  'subtitle' => 'Here is how your business is trading today, ' . date('l, d M Y') . '.',
  'actions'  => $crmBtn,
]) ?>

<!-- KPI tiles -->
<div class="grid grid-cols-1 min-[420px]:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6 gap-4 mb-6">
  <?php
  $cur  = CURRENCY_SYMBOL;
  $kpis = [
    ['key' => 'products', 'label' => 'Total products',          'value' => number_format($totalProducts), 'sub' => 'Products in your list'],
    ['key' => 'value',    'label' => 'Total stock value',       'value' => Money::format($totalInvValue), 'prefix' => $cur, 'sub' => 'All stock now, at cost price'],
    ['key' => 'sales',    'label' => 'Total sales today',       'value' => Money::format($todayRevenue), 'prefix' => $cur, 'sub' => "Money from today's sales"],
    ['key' => 'expenses', 'label' => 'Total expenses today',    'value' => Money::format($todayExpenses), 'prefix' => $cur, 'sub' => 'Money spent today'],
    ['key' => 'gross',    'label' => 'Gross profit today',      'value' => Money::format($todayGrossProfit), 'prefix' => $cur, 'sub' => 'Sales minus what the items cost you'],
    ['key' => 'net',      'label' => 'Net profit today',        'value' => Money::format($todayNetProfit), 'prefix' => $cur,
     'sub' => ($todayNetProfit > 0 ? 'In profit' : ($todayNetProfit < 0 ? 'At a loss' : 'Break-even')) . ': gross profit minus expenses'],
  ];
  if (!$canMoney) $kpis = array_values(array_filter($kpis, fn($k) => !in_array($k['key'], ['value', 'gross', 'net'], true)));
  foreach ($kpis as $kpi) {
    echo ui_stat($kpi);
  }
  ?>
</div>

<!-- Charts -->
<div class="grid grid-cols-1 lg:grid-cols-3 gap-4 mb-6">
  <?= ui_panel_open(['title' => 'Sales and expenses', 'eyebrow' => 'Last 30 days', 'class' => 'lg:col-span-2']) ?>
  <div class="relative h-64 sm:h-72"><canvas id="chartMain"></canvas></div>
  <?= ui_panel_close() ?>
  <?php if ($canMoney): ?>
  <?= ui_panel_open(['title' => 'Gross profit', 'eyebrow' => 'Last 30 days']) ?>
  <div class="relative h-64 sm:h-72"><canvas id="chartProfit"></canvas></div>
  <?= ui_panel_close() ?>
  <?php endif; ?>
</div>

<!-- Low stock -->
<?php if ($lowStockItems): ?>
  <div class="bg-warning-bg border border-warning-border rounded-2xl p-5">
    <h2 class="text-sm font-semibold text-warning-fg mb-3 flex items-center gap-2">
      <?= ui_icon('alert', 'w-4 h-4', 2) ?>
      Low stock alert (<?= count($lowStockItems) ?> product<?= count($lowStockItems) > 1 ? 's' : '' ?>)
    </h2>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
      <?php foreach ($lowStockItems as $item): ?>
        <div class="flex items-center justify-between bg-surface rounded-lg px-3 py-2 border border-line">
          <span class="text-sm font-medium text-ink"><?= e($item['name']) ?></span>
          <span class="text-sm font-bold tnum <?= $item['quantity'] == 0 ? 'text-danger' : 'text-warning-fg' ?>">
            <?= number_format($item['quantity'], 0) ?> / <?= number_format($item['reorder_level'], 0) ?> <?= e($item['unit']) ?>
          </span>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
<?php else: ?>
  <div class="bg-success-bg border border-success-border rounded-2xl p-4 text-success-fg text-sm flex items-center gap-2">
    <?= ui_icon('check-circle', 'w-4 h-4', 2) ?> All products are above their reorder levels.
  </div>
<?php endif; ?>

<script nonce="<?= csp_nonce() ?>">
  const labels = <?= $chartLabels ?>;
  const sales = <?= $chartSales ?>;
  const expense = <?= $chartExpense ?>;
  const profit = <?= $chartProfit ?>;

  // Colors come from the design tokens so the charts follow the theme.
  const _c = getComputedStyle(document.documentElement);
  const cRevenue = (_c.getPropertyValue('--primary') || '#0E9F6E').trim();
  const cExpense = (_c.getPropertyValue('--warning') || '#D9820A').trim();
  const cProfit = (_c.getPropertyValue('--secondary') || '#4B45E0').trim();
  const cGrid = (_c.getPropertyValue('--border') || '#E4E7EF').trim();
  const cText = (_c.getPropertyValue('--text-3') || '#7A7F91').trim();
  const sym = <?= json_encode(html_entity_decode(CURRENCY_SYMBOL, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?>;
  const compact = new Intl.NumberFormat('en-NG', { notation: 'compact', maximumFractionDigits: 1 });
  const money = v => (v < 0 ? '-' : '') + sym + compact.format(Math.abs(v));
  const moneyFull = v => (v < 0 ? '-' : '') + sym + Math.abs(v).toLocaleString('en-NG', { maximumFractionDigits: 2 });
  const common = {
    responsive: true,
    maintainAspectRatio: false,
    interaction: { mode: 'index', intersect: false },
    plugins: {
      legend: { position: 'bottom', labels: { color: cText, boxWidth: 10, boxHeight: 10, usePointStyle: true, pointStyle: 'rectRounded' } },
      tooltip: { callbacks: { label: c => ' ' + c.dataset.label + ': ' + moneyFull(c.parsed.y) } }
    },
    scales: {
      x: { grid: { display: false }, ticks: { color: cText, maxRotation: 0, autoSkip: true, maxTicksLimit: 7 } },
      y: { beginAtZero: true, grid: { color: cGrid }, ticks: { color: cText, callback: money, maxTicksLimit: 6 } }
    }
  };

  new Chart(document.getElementById('chartMain'), {
    type: 'bar',
    data: {
      labels,
      datasets: [{
          label: 'Revenue',
          data: sales,
          backgroundColor: cRevenue,
          borderRadius: 4
        },
        {
          label: 'Expenses',
          data: expense,
          backgroundColor: cExpense,
          borderRadius: 4
        },
      ]
    },
    options: common
  });

<?php if ($canMoney): ?>
  if (document.getElementById('chartProfit')) new Chart(document.getElementById('chartProfit'), {
    type: 'line',
    data: {
      labels,
      datasets: [{
        label: 'Gross profit',
        data: profit,
        borderColor: cProfit,
        backgroundColor: cProfit + '22',
        fill: true,
        tension: 0.4,
        pointRadius: 0
      }]
    },
    options: common
  });
<?php endif; ?>
</script>

<?php
$content = ob_get_clean();
renderView('_dummy', ['pageTitle' => 'Dashboard', 'content' => $content]);
