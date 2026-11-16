<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$report = $_GET['report'] ?? 'inventory';
$from   = Sanitize::date($_GET['from'] ?? date('Y-m-01')) ?? date('Y-m-01');
$to     = Sanitize::date($_GET['to']   ?? date('Y-m-d'))  ?? date('Y-m-d');
$export = isset($_GET['export']);
$tenantId = Tenant::id(); // reports.php runs raw queries; scope every one (NFR-SEC-01)

function csvOut(array $headers, array $rows, string $filename): never
{
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    csv_put($out, $headers);
    foreach ($rows as $r) csv_put($out, $r);
    fclose($out);
    exit;
}

// ── REPORTS DATA ──────────────────────────────────────────────────────────────
$data = [];
$title = '';

switch ($report) {
  case 'inventory':
    $title = 'Inventory Report';
    $data  = Database::fetchAll(
        "SELECT p.name, c.name AS category, p.unit, p.cost_price, p.selling_price,
                COALESCE(i.quantity,0) AS quantity,
                ROUND(COALESCE(i.quantity,0) * p.cost_price) AS inventory_value,
                CASE WHEN COALESCE(i.quantity,0)=0 THEN 'Out of Stock'
                     WHEN COALESCE(i.quantity,0)<=p.reorder_level THEN 'Low'
                     ELSE 'OK' END AS stock_status
         FROM products p
         LEFT JOIN categories c ON c.id=p.category_id
         LEFT JOIN inventory i ON i.product_id=p.id
         WHERE p.is_deleted=0 AND p.tenant_id=?
         ORDER BY p.name",
        [$tenantId]
    );
    if ($export) csvOut(
        ['Product','Category','Unit','Cost Price','Selling Price','Quantity','Inventory Value','Status'],
        array_map(fn($r)=>[$r['name'],$r['category'],$r['unit'],Money::input((int)$r['cost_price']),Money::input((int)$r['selling_price']),$r['quantity'],Money::input((int)$r['inventory_value']),$r['stock_status']], $data),
        'inventory_report.csv'
    );
    break;

  case 'sales':
    $title = 'Sales Report';
    $salesSql = "SELECT s.id, s.sale_date, s.revenue - COALESCE(rt.net, 0) AS revenue, s.cogs - COALESCE(rt.cogs, 0) AS cogs,
                        (s.revenue - COALESCE(rt.net, 0)) - (s.cogs - COALESCE(rt.cogs, 0)) AS gross_profit, s.status
                 FROM sales s
                 LEFT JOIN (SELECT sale_id, SUM(refund_net) AS net, SUM(cogs_restored) AS cogs FROM `returns` WHERE tenant_id = ? GROUP BY sale_id) rt ON rt.sale_id = s.id
                 WHERE s.sale_date BETWEEN ? AND ? AND s.tenant_id = ?";
    $productsFor = function (array $ids): array {
        if (!$ids) return [];
        $out = [];
        foreach (Database::fetchAll('SELECT si.sale_id, p.name FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id IN (' . implode(',', array_map('intval', $ids)) . ') ORDER BY p.name') as $r) $out[(int)$r['sale_id']][] = $r['name'];
        return array_map(fn($n) => implode(', ', $n), $out);
    };
    if ($export) {
        // Streamed in chunks, so the first bytes arrive at once whatever the size.
        header('Content-Type: text/csv');
        header('Content-Disposition: attachment; filename="sales_report_' . $from . '_' . $to . '.csv"');
        $out = fopen('php://output', 'w');
        csv_put($out, ['Sale #','Date','Products','Revenue','COGS','Gross Profit','Status']);
        $last = PHP_INT_MAX;
        while (true) {
            $chunk = Database::fetchAll($salesSql . ' AND s.id < ? ORDER BY s.id DESC LIMIT 1000', [$tenantId, $from, $to, $tenantId, $last]);
            if (!$chunk) break;
            $names = $productsFor(array_column($chunk, 'id'));
            foreach ($chunk as $r) csv_put($out, [$r['id'], $r['sale_date'], $names[(int)$r['id']] ?? '', Money::input((int)$r['revenue']), Money::input((int)$r['cogs']), Money::input((int)$r['gross_profit']), $r['status']]);
            $last = (int)end($chunk)['id'];
            flush();
        }
        fclose($out);
        exit;
    }
    // The page shows the latest 500; the CSV has them all.
    $data = Database::fetchAll($salesSql . ' ORDER BY s.sale_date DESC, s.id DESC LIMIT 500', [$tenantId, $from, $to, $tenantId]);
    $names = $productsFor(array_column($data, 'id'));
    foreach ($data as &$row) $row['products'] = $names[(int)$row['id']] ?? '';
    unset($row);
    break;

  case 'expenses':
    $title = 'Expense Report';
    $data  = Database::fetchAll(
        "SELECT expense_date, category, amount, description FROM expenses
         WHERE expense_date BETWEEN ? AND ? AND tenant_id=?
         ORDER BY expense_date DESC",
        [$from, $to, $tenantId]
    );
    if ($export) csvOut(
        ['Date','Category','Amount','Description'],
        array_map(fn($r)=>[$r['expense_date'],ExpenseModel::label((string)$r['category']),Money::input((int)$r['amount']),$r['description']], $data),
        "expenses_report_{$from}_{$to}.csv"
    );
    break;

  case 'movements':
    $title = 'Stock Movement Report';
    $data  = Database::fetchAll(
        "SELECT sm.created_at, p.name AS product, sm.movement_type, sm.quantity, sm.notes
         FROM stock_movements sm
         JOIN products p ON p.id=sm.product_id
         WHERE sm.created_at >= TIMESTAMP(?) AND sm.created_at < DATE_ADD(?, INTERVAL 1 DAY) AND sm.tenant_id=?
         ORDER BY sm.created_at DESC",
        [$from, $to, $tenantId]
    );
    if ($export) csvOut(
        ['Date/Time','Product','Type','Quantity','Notes'],
        array_map(fn($r)=>[$r['created_at'],$r['product'],$r['movement_type'],$r['quantity'],$r['notes']], $data),
        "movements_report_{$from}_{$to}.csv"
    );
    break;

  case 'reconciliation':
    $title = 'Opening/Closing Reconciliation';
    $reconcDate = Sanitize::date($_GET['date'] ?? date('Y-m-d')) ?? date('Y-m-d');
    $data  = ClosingStockModel::reconciliationReport($reconcDate);
    if ($export) csvOut(
        ['Product','Unit','Opening Qty','Expected Closing','Actual Closing','Variance','Notes'],
        array_map(fn($r)=>[$r['name'],$r['unit'],$r['opening_qty'],$r['expected_qty'],$r['closing_qty'],$r['variance'],$r['notes']], $data),
        "reconciliation_{$reconcDate}.csv"
    );
    break;
}

ob_start(); ?>

<!-- Report tabs -->
<div class="flex flex-wrap gap-2 mb-5">
  <?php
  $tabs = [
    'inventory'      => 'Inventory',
    'sales'          => 'Sales',
    'expenses'       => 'Expenses',
    'movements'      => 'Stock Changes',
    'reconciliation' => 'Reconciliation',
  ];
  foreach ($tabs as $key => $label):
    $active = $report === $key;
  ?>
  <a href="?report=<?= $key ?>&from=<?= $from ?>&to=<?= $to ?>"
     class="px-4 py-2 rounded-lg text-sm font-medium <?= $active ? 'bg-blue-600 text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50' ?>">
    <?= $label ?>
  </a>
  <?php endforeach; ?>
</div>

<!-- Date filter -->
<form class="flex flex-wrap gap-3 mb-5 items-center" method="GET">
  <input type="hidden" name="report" value="<?= $report ?>">
  <?php if ($report === 'reconciliation'): ?>
  <label class="text-sm font-medium text-slate-700">Date:</label>
  <input type="date" name="date" value="<?= $reconcDate ?? date('Y-m-d') ?>"
         class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <?php else: ?>
  <input type="date" name="from" value="<?= $from ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <span class="text-slate-400 text-sm">to</span>
  <input type="date" name="to" value="<?= $to ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <?php endif; ?>
  <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 rounded-lg text-sm">Apply Date Range</button>
  <a href="?report=<?= $report ?>&from=<?= $from ?>&to=<?= $to ?><?= isset($reconcDate) ? '&date='.$reconcDate : '' ?>&export=1"
     class="px-4 py-2 border border-slate-300 bg-white rounded-lg text-sm hover:bg-slate-50">⬇ CSV Export</a>
</form>

<!-- Report table -->
<div class="bg-white rounded-xl border border-slate-100 shadow-sm overflow-hidden">
  <div class="overflow-x-auto">
    <?php if (empty($data)): ?>
    <p class="px-6 py-12 text-center text-slate-400">No data for the selected period.</p>
    <?php elseif ($report === 'inventory'): ?>
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Qty</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Cost</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Selling</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Inv. Value</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($data as $r): ?>
        <tr>
          <td class="px-4 py-2.5 font-medium"><?= e($r['name']) ?></td>
          <td class="px-4 py-2.5 text-slate-500"><?= e($r['category']) ?></td>
          <td class="px-4 py-2.5 text-right font-mono"><?= fmt_qty($r['quantity']) ?></td>
          <td class="px-4 py-2.5 text-right"><?= money($r['cost_price']) ?></td>
          <td class="px-4 py-2.5 text-right"><?= money($r['selling_price']) ?></td>
          <td class="px-4 py-2.5 text-right font-medium"><?= money($r['inventory_value']) ?></td>
          <td class="px-4 py-2.5">
            <?php $sc=['OK'=>'bg-green-100 text-green-700','Low'=>'bg-amber-100 text-amber-700','Out of Stock'=>'bg-red-100 text-red-700']; ?>
            <span class="px-2 py-0.5 rounded text-xs font-medium <?= $sc[$r['stock_status']] ?? '' ?>"><?= $r['stock_status'] ?></span>
          </td>
        </tr>
        <?php endforeach; ?>
        <tr class="bg-slate-50 font-semibold">
          <td colspan="5" class="px-4 py-2.5 text-right">Total Inventory Value:</td>
          <td class="px-4 py-2.5 text-right text-blue-700"><?= money(array_sum(array_column($data,'inventory_value'))) ?></td>
          <td></td>
        </tr>
      </tbody>
    </table>

    <?php elseif ($report === 'sales'): ?>
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Sale #</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Products</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Revenue</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">COGS</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Gross Profit</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($data as $r): ?>
        <tr class="<?= $r['status']==='cancelled'?'opacity-50':'' ?>">
          <td class="px-4 py-2.5 font-mono"><a class="inline-block py-2 text-primary-strong font-semibold hover:underline" href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$r['id'] ?>">#<?= (int)$r['id'] ?></a></td>
          <td class="px-4 py-2.5 text-slate-600"><?= $r['sale_date'] ?></td>
          <td class="px-4 py-2.5 text-slate-500 text-xs"><?= e($r['products']) ?></td>
          <td class="px-4 py-2.5 text-right"><?= money($r['revenue']) ?></td>
          <td class="px-4 py-2.5 text-right text-red-600"><?= money($r['cogs']) ?></td>
          <td class="px-4 py-2.5 text-right text-green-700 font-medium"><?= money($r['gross_profit']) ?></td>
          <td class="px-4 py-2.5"><span class="px-2 py-0.5 rounded text-xs font-medium <?= $r['status']==='completed'?'bg-green-100 text-green-700':'bg-red-100 text-red-700' ?>"><?= $r['status'] ?></span></td>
        </tr>
        <?php endforeach; ?>
        <?php $completed = array_filter($data, fn($r)=>$r['status']==='completed'); ?>
        <tr class="bg-slate-50 font-semibold">
          <td colspan="3" class="px-4 py-2.5 text-right">Totals (completed):</td>
          <td class="px-4 py-2.5 text-right"><?= money(array_sum(array_column($completed,'revenue'))) ?></td>
          <td class="px-4 py-2.5 text-right text-red-600"><?= money(array_sum(array_column($completed,'cogs'))) ?></td>
          <td class="px-4 py-2.5 text-right text-green-700"><?= money(array_sum(array_column($completed,'gross_profit'))) ?></td>
          <td></td>
        </tr>
      </tbody>
    </table>

    <?php elseif ($report === 'expenses'): ?>
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Amount</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Description</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($data as $r): ?>
        <tr>
          <td class="px-4 py-2.5 text-slate-600"><?= $r['expense_date'] ?></td>
          <td class="px-4 py-2.5"><span class="px-2 py-0.5 bg-orange-100 text-orange-700 rounded text-xs font-medium"><?= e(ExpenseModel::label((string)$r['category'])) ?></span></td>
          <td class="px-4 py-2.5 text-right font-medium text-red-700"><?= money($r['amount']) ?></td>
          <td class="px-4 py-2.5 text-slate-500 text-xs"><?= e($r['description'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
        <tr class="bg-slate-50 font-semibold">
          <td colspan="2" class="px-4 py-2.5 text-right">Total:</td>
          <td class="px-4 py-2.5 text-right text-red-700"><?= money(array_sum(array_column($data,'amount'))) ?></td>
          <td></td>
        </tr>
      </tbody>
    </table>

    <?php elseif ($report === 'movements'): ?>
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Date/Time</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Type</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Quantity</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($data as $r): ?>
        <tr>
          <td class="px-4 py-2.5 text-slate-500 text-xs"><?= $r['created_at'] ?></td>
          <td class="px-4 py-2.5 font-medium"><?= e($r['product']) ?></td>
          <td class="px-4 py-2.5"><span class="px-2 py-0.5 bg-blue-100 text-blue-700 rounded text-xs"><?= $r['movement_type'] ?></span></td>
          <td class="px-4 py-2.5 text-right font-mono <?= $r['quantity'] >= 0 ? 'text-green-700' : 'text-red-600' ?>">
            <?= ($r['quantity']>=0?'+':'').fmt_qty($r['quantity']) ?>
          </td>
          <td class="px-4 py-2.5 text-slate-400 text-xs"><?= e($r['notes'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>

    <?php elseif ($report === 'reconciliation'): ?>
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Opening</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Expected Closing</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Actual Closing</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Variance</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Notes</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php foreach ($data as $r): ?>
        <tr>
          <td class="px-4 py-2.5 font-medium"><?= e($r['name']) ?> <span class="text-slate-400 text-xs"><?= e($r['unit']) ?></span></td>
          <td class="px-4 py-2.5 text-right font-mono"><?= fmt_qty($r['opening_qty']) ?></td>
          <td class="px-4 py-2.5 text-right font-mono"><?= fmt_qty($r['expected_qty']) ?></td>
          <td class="px-4 py-2.5 text-right font-mono"><?= fmt_qty($r['closing_qty']) ?></td>
          <td class="px-4 py-2.5 text-right font-mono <?= $r['variance'] > 0 ? 'text-green-600' : ($r['variance'] < 0 ? 'text-red-600' : 'text-slate-400') ?>">
            <?= ($r['variance']>0?'+':'').fmt_qty($r['variance']) ?>
          </td>
          <td class="px-4 py-2.5 text-slate-400 text-xs"><?= e($r['notes'] ?? '') ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => $title, 'content' => $content]);
