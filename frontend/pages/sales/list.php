<?php
$newSale = $dayOpen
    ? bz_button('New sale', ['href' => BASE_URL . '/sales.php?action=new', 'icon' => 'plus', 'class' => 'flex-1 sm:flex-none'])
    : '<span class="inline-flex items-center h-11 px-4 rounded-lg bg-surface-3 text-ink-3 text-base font-semibold" title="No business day is open.">Day not open</span>';
$filtered = (bool)array_filter($filters);
$headers  = ['Sale', 'Date', 'Customer', 'Sold by', ['Total', 'right']];
if ($canMoney) { $headers[] = ['Cost', 'right']; $headers[] = ['Profit', 'right']; }
$headers[] = 'Status';
?>
<?php
$dateIn = fn(string $n, string $label) => bz_input($n, ['type' => 'date', 'value' => $filters[$n], 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);
$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">' . $dateIn('from', 'From date') . $dateIn('to', 'To date')
    . bz_select('status', ['' => 'All sales', 'completed' => 'Completed', 'cancelled' => 'Voided'], $filters['status'], ['aria-label' => 'Status', 'data-autosubmit' => true, 'class' => 'w-full sm:w-40'])
    . ($filtered ? bz_link('Clear', BASE_URL . '/sales.php') : '') . '</form>';
?>
<?= bz_page('Sales', ['subtitle' => 'Every sale, newest first.']) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filterForm, $newSale) ?>
  <?php if (!$sales): ?>
  <?= $filtered
      ? bz_empty('No sales match these filters.', bz_button('Clear filters', ['href' => BASE_URL . '/sales.php', 'variant' => 'secondary']))
      : bz_empty('No sales yet.', $dayOpen ? bz_button('Record your first sale', ['href' => BASE_URL . '/sales.php?action=new']) : '') ?>
  <?php else: ?>
  <?= bz_table_open($headers) ?>
    <?php foreach ($sales as $s): $done = $s['status'] === 'completed'; ?>
    <tr class="<?= bz_tr_class() ?> cursor-pointer" data-href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$s['id'] ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$s['id'] ?>" class="font-semibold text-primary-strong hover:underline">#<?= (int)$s['id'] ?></a></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y', strtotime($s['sale_date'])) ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($s['customer_name'] ?: 'Walk-in') ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($s['created_by_username'] ?: '-') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($s['revenue']) ?></td>
      <?php if ($canMoney): ?>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money($s['cogs']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink"><?= money($s['gross_profit']) ?></td>
      <?php endif; ?>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($done ? 'Completed' : 'Voided', $done ? 'success' : 'danger') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'sales') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
