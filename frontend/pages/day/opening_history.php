<?php
// Opening stock history for one date; read only.
$dateForm = '<form method="GET" class="flex flex-1 items-center gap-3 min-w-0">'
    . bz_input('date', ['type' => 'date', 'value' => $date, 'max' => date('Y-m-d'), 'aria-label' => 'Date', 'data-autosubmit' => true, 'class' => 'sm:w-44'])
    . '</form>';
?>
<?= bz_page('Opening stock', ['subtitle' => 'History for ' . date('D, j M Y', strtotime($date)) . '. Open a new day from the dashboard to record stock.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($dateForm) ?>
  <?php if (empty($products)): ?>
  <?= bz_empty('No active products found.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', 'Unit', ['Current stock', 'right'], ['Opening quantity', 'right'], 'Notes']) ?>
    <?php foreach ($products as $p): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($p['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($p['unit']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= fmt_qty($p['current_quantity']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= $p['recorded_quantity'] !== null ? fmt_qty($p['recorded_quantity']) : '-' ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($p['notes'] ?? '') ?: '-' ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
