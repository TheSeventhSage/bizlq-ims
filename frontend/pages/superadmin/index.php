<?php
// Tenant directory: platform figures, search and plan filter, one row per business.
$total  = (int)($pg['total'] ?? count($tenants));
$active = $filters['search'] !== '' || $filters['plan'] !== '';
$kpis = [
    ['Total tenants', number_format($metrics['total_tenants']), ''],
    ['Active Pro', number_format($metrics['active_pro']), ''],
    ['Free', number_format($metrics['free']), ''],
    ['Total revenue', CURRENCY_SYMBOL . Money::format($metrics['total_revenue']), ''],
    ['Expiring soon', number_format($metrics['expiring_soon']), bz_tip('Pro plans that end within the next 30 days.')],
];
$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">'
    . bz_search('sa_search', 'Search business name', ['name' => 'search', 'value' => $filters['search']])
    . bz_select('plan', ['' => 'All plans', 'pro' => 'Pro', 'free' => 'Free'], $filters['plan'], ['aria-label' => 'Plan', 'data-autosubmit' => true, 'class' => 'w-full sm:w-40'])
    . '</form>';
$clear = $active ? bz_button('Clear filters', ['href' => BASE_URL . '/superadmin/index.php', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']) : '';
?>
<?= bz_page('Tenants', ['subtitle' => number_format($total) . ($total === 1 ? ' business' : ' businesses') . ($active ? ' match' : '')]) ?>

<?php if ($crmSt): ?>
<div class="mb-4 space-y-3">
  <?php if ($crmSt['oldest_pending_age_s'] !== null && $crmSt['oldest_pending_age_s'] > 900): ?>
  <div class="rounded-xl border border-line bg-warning-bg px-4 py-3 text-sm text-warning-fg" role="status">
    Customer sync is behind: <?= (int)$crmSt['pending'] ?> change(s) waiting, the oldest for <?= (int)round($crmSt['oldest_pending_age_s'] / 60) ?> minutes. Check that the Customers app's pull job is running.
  </div>
  <?php endif; ?>
  <?php if ($crmSt['retention_warning']): ?>
  <div class="rounded-xl border border-line bg-warning-bg px-4 py-3 text-sm text-warning-fg" role="status"><?= e($crmSt['retention_warning']) ?></div>
  <?php endif; ?>
</div>
<?php endif; ?>

<div class="grid grid-cols-2 lg:grid-cols-3 gap-4 mb-5">
  <?php foreach ($kpis as [$label, $value, $side]): ?>
  <?= bz_stat(['title' => $label, 'value' => $value, 'side' => $side]) ?>
  <?php endforeach; ?>
</div>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filterForm, $clear) ?>
  <?php if (empty($tenants)): ?>
  <?= bz_empty('No tenants found.') ?>
  <?php else: ?>
  <?= bz_table_open(['Business', 'Plan', 'Signed up', 'Last login', ['Products', 'right'], ['Sales', 'right'], 'Last sale', '']) ?>
    <?php foreach ($tenants as $t):
      $isPro   = TenantModel::isProRow($t);
      $expired = $t['plan'] === 'pro' && !$isPro;
      $href    = BASE_URL . '/superadmin/tenant_detail.php?id=' . (int)$t['id'];
    ?>
    <tr class="<?= bz_tr_class() ?>" data-href="<?= e($href) ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($t['business_name']) ?> <span class="text-sm font-normal text-ink-3">#<?= (int)$t['id'] ?></span></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $isPro ? bz_badge('Pro', 'success') : ($expired ? bz_badge('Expired', 'warning') : bz_badge('Free')) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e(date('j M Y', strtotime($t['created_at']))) ?></td>
      <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= $t['last_login_at'] ? e(date('j M Y, H:i', strtotime($t['last_login_at']))) : '-' ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= number_format((int)$t['product_count']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= number_format((int)$t['sales_count']) ?></td>
      <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= $t['last_sale_date'] ? e(date('j M Y', strtotime($t['last_sale_date']))) : '-' ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([bz_menu_link('Manage', $href)]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'tenants') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
