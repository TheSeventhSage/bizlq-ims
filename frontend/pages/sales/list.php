<?php
$newSale = $dayOpen
    ? bz_button('New sale', ['href' => BASE_URL . '/sales.php?action=new', 'icon' => 'plus', 'class' => 'flex-1 sm:flex-none'])
    : '<span class="inline-flex items-center h-11 px-4 rounded-lg bg-surface-3 text-ink-3 text-base font-semibold" title="No business day is open.">Day not open</span>';
$filtered = (bool)array_filter($filters);
$headers  = ['Sale', 'Date', 'Customer', 'Sold by', ['Total', 'right']];
if ($canMoney) { $headers[] = ['Cost', 'right']; $headers[] = ['Profit', 'right']; }
$headers[] = 'Status';
?>
<?= bz_page('Sales', ['subtitle' => 'Every sale, newest first.', 'actions' => $newSale]) ?>

<form method="GET" class="mb-5 grid grid-cols-2 sm:flex sm:flex-wrap sm:items-end gap-3">
  <?= bz_field('From', bz_input('from', ['type' => 'date', 'id' => 'f-from', 'value' => $filters['from'], 'class' => 'sm:w-44']), ['for' => 'f-from']) ?>
  <?= bz_field('To', bz_input('to', ['type' => 'date', 'id' => 'f-to', 'value' => $filters['to'], 'class' => 'sm:w-44']), ['for' => 'f-to']) ?>
  <?= bz_field('Status', bz_select('status', ['' => 'All', 'completed' => 'Completed', 'cancelled' => 'Voided'], $filters['status'], ['id' => 'f-status', 'class' => 'w-full sm:w-44']), ['for' => 'f-status']) ?>
  <div class="flex items-end gap-3">
    <?= bz_button('Filter', ['type' => 'submit', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']) ?>
    <?php if ($filtered) echo bz_link('Clear', BASE_URL . '/sales.php'); ?>
  </div>
</form>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$sales): ?>
  <?= $filtered
      ? bz_empty('No sales match these filters.', bz_button('Clear filters', ['href' => BASE_URL . '/sales.php', 'variant' => 'secondary']))
      : bz_empty('No sales yet.', $dayOpen ? bz_button('Record your first sale', ['href' => BASE_URL . '/sales.php?action=new']) : '') ?>
  <?php else: ?>
  <?= bz_table_open($headers) ?>
    <?php foreach ($sales as $s): $done = $s['status'] === 'completed'; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class() ?>"><a href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$s['id'] ?>" class="inline-flex items-center min-h-[44px] font-semibold text-primary-strong hover:underline">#<?= (int)$s['id'] ?></a></td>
      <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= date('j M Y', strtotime($s['sale_date'])) ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($s['customer_name'] ?: 'Walk-in') ?></td>
      <td class="<?= bz_td_class('muted') ?> rt-skip"><?= e($s['created_by_username'] ?: '-') ?></td>
      <td class="<?= bz_td_class('right') ?> font-semibold text-ink"><?= money($s['revenue']) ?></td>
      <?php if ($canMoney): ?>
      <td class="<?= bz_td_class('right') ?> text-ink-2 rt-skip"><?= money($s['cogs']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink rt-skip"><?= money($s['gross_profit']) ?></td>
      <?php endif; ?>
      <td class="<?= bz_td_class() ?>"><?= bz_badge($done ? 'Completed' : 'Voided', $done ? 'success' : 'danger') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'sales') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
