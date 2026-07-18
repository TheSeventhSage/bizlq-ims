<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Views/view_helper.php';
SuperAdminAuth::start();
SuperAdminAuth::require();

$id   = (int)($_GET['id'] ?? 0);
$page = $_GET['page'] ?? 'dashboard';
$allowedPages = ['dashboard','products','sales','inventory','expenses','financial'];
if (!in_array($page, $allowedPages, true)) $page = 'dashboard';

$tenant = $id ? TenantModel::find($id) : null;
if (!$tenant) {
    http_response_code(404);
    renderSuperAdmin('', ['pageTitle' => 'Not Found', 'content' =>
        '<div class="max-w-lg mx-auto text-center py-20"><h1 class="text-3xl font-bold text-slate-900 mb-2">404</h1>'
        . '<p class="text-slate-600 mb-6">That tenant doesn\'t exist.</p>'
        . '<a href="' . BASE_URL . '/superadmin/index.php" class="text-red-600 hover:underline text-sm font-medium">← Back to Tenants</a></div>']);
    exit;
}

// FR-SA-06: log every read-only tenant-data view, noting which page.
SuperAdminAuth::log('view_tenant_data', $id, "Viewed {$page}");

$tid     = (int)$tenant['id'];
$pager   = max(1, (int)($_GET['p'] ?? 1));
$baseUrl = BASE_URL . '/superadmin/tenant_view.php?id=' . $tid . '&page=' . $page;

// Sub-nav across the read-only pages.
$navHtml = '<div class="flex flex-wrap gap-2 mb-5">';
foreach ($allowedPages as $dp) {
    $active = $dp === $page ? 'bg-slate-800 text-white' : 'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50';
    $navHtml .= '<a href="' . BASE_URL . '/superadmin/tenant_view.php?id=' . $tid . '&page=' . $dp . '"'
              . ' class="px-4 py-2 rounded-lg text-sm font-medium capitalize ' . $active . '">' . $dp . '</a>';
}
$navHtml .= '</div>';

ob_start();
echo $navHtml;

switch ($page) {
    case 'dashboard':
        $totalProducts = InventoryModel::totalProducts($tid);
        $invValue      = InventoryModel::totalValue($tid);
        $todayRev      = SaleModel::todayRevenue($tid);
        $todayExp      = ExpenseModel::todayTotal($tid);
        $todayGp       = SaleModel::todayGrossProfit($tid);
        $lowStock      = InventoryModel::lowStockProducts($tid);
        $kpis = [
            ['Total Products', number_format($totalProducts), ''],
            ['Inventory Value', number_format($invValue, 2), CURRENCY_SYMBOL],
            ["Today's Revenue", number_format($todayRev, 2), CURRENCY_SYMBOL],
            ["Today's Expenses", number_format($todayExp, 2), CURRENCY_SYMBOL],
            ['Gross Profit', number_format($todayGp, 2), CURRENCY_SYMBOL],
        ]; ?>
        <div class="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-6">
          <?php foreach ($kpis as [$l,$v,$pre]): ?>
          <div class="bg-white rounded-xl p-4 border border-slate-200 shadow-sm">
            <p class="text-xs font-medium text-slate-500 mb-2"><?= $l ?></p>
            <p class="text-xl font-bold text-slate-900"><?= $pre ?><?= $v ?></p>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-5">
          <h2 class="text-sm font-semibold text-slate-700 mb-3">Low Stock (<?= count($lowStock) ?>)</h2>
          <?php if (empty($lowStock)): ?>
          <p class="text-sm text-slate-400">All products above reorder level.</p>
          <?php else: ?>
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2">
            <?php foreach ($lowStock as $i): ?>
            <div class="flex items-center justify-between bg-slate-50 rounded-lg px-3 py-2">
              <span class="text-sm text-slate-800"><?= e($i['name']) ?></span>
              <span class="text-sm font-bold <?= $i['quantity']==0?'text-red-600':'text-amber-600' ?>"><?= number_format($i['quantity'],0) ?> / <?= number_format($i['reorder_level'],0) ?></span>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
        <?php
        break;

    case 'products':
        $res  = ProductModel::all([], $pager, $tid);
        $rows = $res['data']; $pg = $res['pagination']; ?>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200"><tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Name</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Cost</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Price</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Qty</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php if (empty($rows)): ?><tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">No products.</td></tr>
              <?php else: foreach ($rows as $r): ?>
              <tr><td class="px-4 py-3 font-medium text-slate-900"><?= e($r['name']) ?></td>
                <td class="px-4 py-3 text-slate-600"><?= e($r['category_name']) ?></td>
                <td class="px-4 py-3 text-right"><?= money($r['cost_price']) ?></td>
                <td class="px-4 py-3 text-right"><?= money($r['selling_price']) ?></td>
                <td class="px-4 py-3 text-right font-mono"><?= number_format($r['quantity'],2) ?></td></tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          <?php if ($pg['totalPages']>1): ?><div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div><?php endif; ?>
        </div>
        <?php
        break;

    case 'sales':
        $res  = SaleModel::all([], $pager, $tid);
        $rows = $res['data']; $pg = $res['pagination']; ?>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200"><tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Sale #</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Revenue</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Gross Profit</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php if (empty($rows)): ?><tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">No sales.</td></tr>
              <?php else: foreach ($rows as $r): ?>
              <tr><td class="px-4 py-3 font-mono">#<?= $r['id'] ?></td>
                <td class="px-4 py-3 text-slate-600"><?= $r['sale_date'] ?></td>
                <td class="px-4 py-3 text-right font-medium"><?= money($r['revenue']) ?></td>
                <td class="px-4 py-3 text-right text-green-700"><?= money($r['gross_profit']) ?></td>
                <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= $r['status']==='completed'?'bg-green-100 text-green-700':'bg-red-100 text-red-700' ?>"><?= ucfirst($r['status']) ?></span></td></tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          <?php if ($pg['totalPages']>1): ?><div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div><?php endif; ?>
        </div>
        <?php
        break;

    case 'inventory':
        $res  = InventoryModel::all($pager, $tid);
        $rows = $res['data']; $pg = $res['pagination']; ?>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200"><tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Product</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Qty</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Inv. Value</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Status</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php if (empty($rows)): ?><tr><td colspan="5" class="px-4 py-10 text-center text-slate-400">No inventory.</td></tr>
              <?php else: foreach ($rows as $r):
                $bc = ['Out of Stock'=>'bg-red-100 text-red-700','Low'=>'bg-amber-100 text-amber-700','OK'=>'bg-green-100 text-green-700'][$r['stock_status']] ?? 'bg-slate-100 text-slate-700'; ?>
              <tr><td class="px-4 py-3 font-medium text-slate-900"><?= e($r['name']) ?></td>
                <td class="px-4 py-3 text-slate-600"><?= e($r['category_name']) ?></td>
                <td class="px-4 py-3 text-right font-mono"><?= number_format($r['quantity'],2) ?></td>
                <td class="px-4 py-3 text-right font-medium"><?= money($r['inventory_value']) ?></td>
                <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= $bc ?>"><?= $r['stock_status'] ?></span></td></tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          <?php if ($pg['totalPages']>1): ?><div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div><?php endif; ?>
        </div>
        <?php
        break;

    case 'expenses':
        $res  = ExpenseModel::all([], $pager, $tid);
        $rows = $res['data']; $pg = $res['pagination']; ?>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
          <table class="w-full text-sm">
            <thead class="bg-slate-50 border-b border-slate-200"><tr>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Date</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Category</th>
              <th class="text-right px-4 py-3 font-medium text-slate-600">Amount</th>
              <th class="text-left px-4 py-3 font-medium text-slate-600">Description</th>
            </tr></thead>
            <tbody class="divide-y divide-slate-100">
              <?php if (empty($rows)): ?><tr><td colspan="4" class="px-4 py-10 text-center text-slate-400">No expenses.</td></tr>
              <?php else: foreach ($rows as $r): ?>
              <tr><td class="px-4 py-3 text-slate-600"><?= $r['expense_date'] ?></td>
                <td class="px-4 py-3"><span class="px-2 py-0.5 bg-orange-100 text-orange-700 rounded text-xs font-medium"><?= e($r['category']) ?></span></td>
                <td class="px-4 py-3 text-right font-medium text-red-700"><?= money($r['amount']) ?></td>
                <td class="px-4 py-3 text-slate-500 text-xs"><?= e(mb_strimwidth($r['description'] ?? '', 0, 60, '…')) ?></td></tr>
              <?php endforeach; endif; ?>
            </tbody>
          </table>
          <?php if ($pg['totalPages']>1): ?><div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div><?php endif; ?>
        </div>
        <?php
        break;

    case 'financial':
        $from = date('Y-m-01'); $to = date('Y-m-d');
        $pnl  = FinancialModel::pnl($from, $to, $tid); ?>
        <div class="bg-white rounded-xl border border-slate-200 shadow-sm p-6 max-w-xl">
          <h2 class="text-sm font-semibold text-slate-800 mb-4">Profit &amp; Loss — <?= $from ?> to <?= $to ?></h2>
          <div class="space-y-2 text-sm">
            <div class="flex justify-between py-2 border-b border-slate-100"><span class="text-slate-600">Total Revenue</span><strong class="text-green-700"><?= money($pnl['revenue']) ?></strong></div>
            <div class="flex justify-between py-2 border-b border-slate-100"><span class="text-slate-600">Total COGS</span><span class="text-red-600">(<?= money($pnl['cogs']) ?>)</span></div>
            <div class="flex justify-between py-2 border-b border-slate-200 font-semibold"><span>Gross Profit</span><span class="<?= $pnl['grossProfit']>=0?'text-green-700':'text-red-600' ?>"><?= money($pnl['grossProfit']) ?></span></div>
            <div class="flex justify-between py-2 border-b border-slate-100"><span class="text-slate-600">Total Expenses</span><span class="text-orange-700">(<?= money($pnl['totalExpenses']) ?>)</span></div>
            <div class="flex justify-between py-3 bg-slate-50 rounded-lg px-3 mt-2 font-bold text-base"><span>Net Profit</span><span class="<?= $pnl['netProfit']>=0?'text-green-700':'text-red-600' ?>"><?= money($pnl['netProfit']) ?></span></div>
          </div>
        </div>
        <?php
        break;
}

$content = ob_get_clean();
renderSuperAdmin('', [
    'pageTitle' => $tenant['business_name'] . ' — ' . ucfirst($page),
    'content'   => $content,
    'banner'    => 'Viewing ' . $tenant['business_name'],
]);
