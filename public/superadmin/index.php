<?php
define('IMS_NO_TENANT_SESSION', true);
require_once __DIR__ . '/../../src/bootstrap.php';
require_once __DIR__ . '/../../src/Views/view_helper.php';
SuperAdminAuth::start();
SuperAdminAuth::require();

$metrics = TenantModel::platformMetrics();

$page    = max(1, (int)($_GET['page'] ?? 1));
$filters = [
    'search' => Sanitize::string($_GET['search'] ?? ''),
    'plan'   => $_GET['plan'] ?? '',
];
$result   = TenantModel::directory($filters, $page);
$tenants  = $result['data'];
$pg       = $result['pagination'];
$baseUrl  = BASE_URL . '/superadmin/index.php?' . http_build_query(array_filter([
    'search' => $filters['search'],
    'plan'   => $filters['plan'],
]));

ob_start(); ?>

<?php
// Customer sync lag: warn past 15 minutes (plan Sec. 4.5). Shown only while the integration is on.
if (Crm::enabled()) {
    $crmSt = FeedModel::stats();
    if ($crmSt['oldest_pending_age_s'] !== null && $crmSt['oldest_pending_age_s'] > 900): ?>
<div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-800 text-sm">
  Customer sync is behind: <?= (int)$crmSt['pending'] ?> change(s) waiting, the oldest for <?= (int)round($crmSt['oldest_pending_age_s'] / 60) ?> minutes. Check that the Customers app's pull job is running.
</div>
<?php endif; if ($crmSt['retention_warning']): ?>
<div class="mb-4 px-4 py-3 bg-amber-50 border border-amber-200 rounded-lg text-amber-800 text-sm"><?= e($crmSt['retention_warning']) ?></div>
<?php endif; } ?>

<!-- Platform KPIs (FR-SA-07) -->
<div class="grid grid-cols-2 lg:grid-cols-5 gap-4 mb-6">
  <?php
  $kpis = [
    ['Total Tenants',  number_format($metrics['total_tenants']), ''],
    ['Active Pro',     number_format($metrics['active_pro']),    ''],
    ['Free',           number_format($metrics['free']),          ''],
    ['Total Revenue',  Money::format($metrics['total_revenue']), CURRENCY_SYMBOL],
    ['Expiring ≤30d',  number_format($metrics['expiring_soon']), ''],
  ];
  foreach ($kpis as [$label, $value, $prefix]): ?>
  <div class="bg-white rounded-xl p-4 border border-slate-200 shadow-sm">
    <p class="text-xs font-medium text-slate-500 mb-2"><?= $label ?></p>
    <p class="text-xl font-bold text-slate-900"><?= $prefix ?><?= $value ?></p>
  </div>
  <?php endforeach; ?>
</div>

<!-- Search / filter -->
<form class="flex flex-wrap gap-2 mb-4" method="GET">
  <input type="text" name="search" placeholder="Search business name…" value="<?= e($filters['search']) ?>"
         class="flex-1 min-w-0 px-3 py-2 border border-slate-300 rounded-lg text-sm">
  <select name="plan" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <option value="">All Plans</option>
    <option value="pro"  <?= $filters['plan']==='pro'?'selected':'' ?>>Pro</option>
    <option value="free" <?= $filters['plan']==='free'?'selected':'' ?>>Free</option>
  </select>
  <button type="submit" class="px-4 py-2 bg-slate-800 hover:bg-slate-900 text-white rounded-lg text-sm">Filter</button>
  <?php if ($filters['search'] || $filters['plan']): ?>
  <a href="<?= BASE_URL ?>/superadmin/index.php" class="px-4 py-2 text-slate-500 hover:text-slate-700 text-sm">Clear</a>
  <?php endif; ?>
</form>

<!-- Tenant directory -->
<div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden">
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-slate-50 border-b border-slate-200">
        <tr>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Business</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Plan</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Signed Up</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Last Login</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Products</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Sales</th>
          <th class="text-left px-4 py-3 font-medium text-slate-600">Last Sale</th>
          <th class="text-right px-4 py-3 font-medium text-slate-600">Actions</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-slate-100">
        <?php if (empty($tenants)): ?>
        <tr><td colspan="8" class="px-4 py-10 text-center text-slate-400">No tenants found.</td></tr>
        <?php else: foreach ($tenants as $t):
          $isPro   = TenantModel::isProRow($t);
          $expired = $t['plan'] === 'pro' && !$isPro;
          if ($isPro)       { $badge = 'bg-green-100 text-green-700'; $label = 'Pro'; }
          elseif ($expired) { $badge = 'bg-amber-100 text-amber-700'; $label = 'Expired'; }
          else              { $badge = 'bg-slate-100 text-slate-600'; $label = 'Free'; }
        ?>
        <tr class="hover:bg-slate-50">
          <td class="px-4 py-3 font-medium text-slate-900"><?= e($t['business_name']) ?> <span class="text-slate-400 text-xs">#<?= $t['id'] ?></span></td>
          <td class="px-4 py-3"><span class="px-2 py-0.5 rounded text-xs font-medium <?= $badge ?>"><?= $label ?></span></td>
          <td class="px-4 py-3 text-slate-500"><?= e(date('d M Y', strtotime($t['created_at']))) ?></td>
          <td class="px-4 py-3 text-slate-500"><?= $t['last_login_at'] ? e(date('d M Y H:i', strtotime($t['last_login_at']))) : '-' ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format((int)$t['product_count']) ?></td>
          <td class="px-4 py-3 text-right font-mono"><?= number_format((int)$t['sales_count']) ?></td>
          <td class="px-4 py-3 text-slate-500"><?= $t['last_sale_date'] ? e($t['last_sale_date']) : '-' ?></td>
          <td class="px-4 py-3 text-right">
            <a href="<?= BASE_URL ?>/superadmin/tenant_detail.php?id=<?= $t['id'] ?>" class="text-red-600 hover:underline text-xs font-medium">Manage</a>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pg['totalPages'] > 1): ?>
  <div class="px-4 py-3 border-t border-slate-100"><?= paginationHtml($pg, $baseUrl) ?></div>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
renderSuperAdmin('', ['pageTitle' => 'Tenants', 'content' => $content]);
