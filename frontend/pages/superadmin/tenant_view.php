<?php
// Read-only view of one business: six pages switched with tabs.
$tabs = [];
foreach ($allowedPages as $dp) $tabs[$dp] = [ucfirst($dp), BASE_URL . '/superadmin/tenant_view.php?id=' . $tid . '&page=' . $dp];
$day = fn($d): string => $d ? date('j M Y', strtotime((string)$d)) : '-';
?>
<?= bz_page(ucfirst($page), ['subtitle' => 'Read-only view of ' . $tenant['business_name'], 'back' => [BASE_URL . '/superadmin/tenant_detail.php?id=' . $tid, $tenant['business_name']]]) ?>
<div class="mb-5"><?= bz_tabs($tabs, $page) ?></div>

<?php if ($page === 'dashboard'):
    $kpis = [
        ['Total products', number_format($totalProducts)],
        ['Inventory value', CURRENCY_SYMBOL . number_format($invValue, 2)],
        ["Today's revenue", CURRENCY_SYMBOL . number_format($todayRev, 2)],
        ["Today's expenses", CURRENCY_SYMBOL . number_format($todayExp, 2)],
        ['Gross profit', CURRENCY_SYMBOL . number_format($todayGp, 2)],
    ]; ?>
<div class="grid grid-cols-2 lg:grid-cols-3 gap-4 mb-5">
  <?php foreach ($kpis as [$l, $v]): ?>
  <?= bz_stat(['title' => $l, 'value' => $v]) ?>
  <?php endforeach; ?>
</div>
<?= bz_card_open(['title' => 'Low stock (' . count($lowStock) . ')', 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (empty($lowStock)): ?>
  <?= bz_empty('All products are above their reorder level.') ?>
  <?php else: ?>
  <ul class="divide-y divide-line border-t border-line">
    <?php foreach ($lowStock as $i): ?>
    <li class="flex items-center justify-between gap-4 px-5 py-3 min-h-[44px]">
      <span class="text-base text-ink min-w-0"><?= e($i['name']) ?></span>
      <span class="text-base font-semibold tabular-nums whitespace-nowrap <?= $i['quantity'] == 0 ? 'text-danger-fg' : 'text-warning-fg' ?>"><?= number_format($i['quantity'], 0) ?> / <?= number_format($i['reorder_level'], 0) ?></span>
    </li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php elseif ($page === 'products'): ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (empty($rows)): ?>
  <?= bz_empty('No products.') ?>
  <?php else: ?>
  <?= bz_table_open(['Name', 'Category', ['Cost', 'right'], ['Price', 'right'], ['Qty', 'right']]) ?>
    <?php foreach ($rows as $r): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($r['category_name']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= money($r['cost_price']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= money($r['selling_price']) ?></td>
      <td class="<?= bz_td_class('right', 'state') ?>"><?= fmt_qty($r['quantity']) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'products') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php elseif ($page === 'sales'): ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (empty($rows)): ?>
  <?= bz_empty('No sales.') ?>
  <?php else: ?>
  <?= bz_table_open(['Sale', 'Date', ['Revenue', 'right'], ['Gross profit', 'right'], 'Status']) ?>
    <?php foreach ($rows as $r): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>">#<?= (int)$r['id'] ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e($day($r['sale_date'])) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= money($r['revenue']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= money($r['gross_profit']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge(ucfirst($r['status']), $r['status'] === 'completed' ? 'success' : 'danger') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'sales') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php elseif ($page === 'inventory'):
    $stockTone = ['Out of Stock' => ['Out of stock', 'danger'], 'Low' => ['Low', 'warning'], 'OK' => ['OK', 'success']]; ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (empty($rows)): ?>
  <?= bz_empty('No inventory.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', 'Category', ['Qty', 'right'], ['Inventory value', 'right'], 'Status']) ?>
    <?php foreach ($rows as $r): [$stLabel, $stTone] = $stockTone[$r['stock_status']] ?? [(string)$r['stock_status'], 'neutral']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($r['category_name']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= fmt_qty($r['quantity']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= money($r['inventory_value']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($stLabel, $stTone) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'products') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php elseif ($page === 'expenses'): ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (empty($rows)): ?>
  <?= bz_empty('No expenses.') ?>
  <?php else: ?>
  <?= bz_table_open(['Date', 'Category', ['Amount', 'right'], 'Description']) ?>
    <?php foreach ($rows as $r): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e($day($r['expense_date'])) ?></td>
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['category']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= money($r['amount']) ?></td>
      <td class="<?= bz_td_class('muted') ?> text-sm"><?= e(mb_strimwidth($r['description'] ?? '', 0, 60, '…')) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'expenses') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php elseif ($page === 'financial'):
    $netTone = fn($v): string => $v >= 0 ? 'text-success-fg' : 'text-danger-fg'; ?>
<?= bz_card_open(['title' => 'Profit and loss', 'note' => $day($from) . ' to ' . $day($to), 'class' => 'max-w-xl']) ?>
  <?= bz_kv([
      ['Total revenue', '<strong>' . money($pnl['revenue']) . '</strong>'],
      ['Cost of goods', '(' . money($pnl['cogs']) . ')'],
      ['Gross profit', '<span class="font-semibold ' . $netTone($pnl['grossProfit']) . '">' . money($pnl['grossProfit']) . '</span>'],
      ['Total expenses', '(' . money($pnl['totalExpenses']) . ')'],
      ['Net profit', '<span class="font-bold ' . $netTone($pnl['netProfit']) . '">' . money($pnl['netProfit']) . '</span>'],
  ]) ?>
<?= bz_card_close() ?>
<?php endif; ?>
