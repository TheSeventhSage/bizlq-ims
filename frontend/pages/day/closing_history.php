<?php
// Closing stock history for one date; read only.
$dateForm = '<form method="GET" class="flex flex-1 items-center gap-3 min-w-0">'
    . bz_input('date', ['type' => 'date', 'value' => $date, 'max' => date('Y-m-d'), 'aria-label' => 'Date', 'data-autosubmit' => true, 'class' => 'sm:w-44'])
    . '</form>';
$action = $canClose ? bz_button('Close this day', ['href' => BASE_URL . '/closing_stock.php?gate=1&date=' . $date, 'class' => 'flex-1 sm:flex-none']) : '';
?>
<?= bz_page('Closing stock', ['subtitle' => 'History for ' . date('D, j M Y', strtotime($date)) . ($canClose ? '.' : '. Close the day from the dashboard to record stock.')]) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($dateForm, $action) ?>
  <?php if (empty($products)): ?>
  <?= bz_empty('No active products found.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', ['Opening', 'right'], ['Sold', 'right'], ['Expected', 'right'], ['Physical count', 'right'], ['Variance', 'right'], 'Notes']) ?>
    <?php foreach ($products as $p):
      $variance = $p['variance'] ?? ($p['physical_quantity'] !== null ? $p['physical_quantity'] - $p['expected_qty'] : null);
      $tone = $variance === null ? '' : ($variance > 0 ? 'text-success-fg' : ($variance < 0 ? 'text-danger-fg' : 'text-ink-3'));
    ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($p['name']) ?> <span class="text-sm font-normal text-ink-3"><?= e($p['unit']) ?></span></td>
      <td class="<?= bz_td_class('right') ?>"><?= fmt_qty($p['opening_qty']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= fmt_qty($p['sold_qty']) ?></td>
      <td class="<?= bz_td_class('right') ?> font-semibold text-ink"><?= fmt_qty($p['expected_qty']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= $p['physical_quantity'] !== null ? fmt_qty($p['physical_quantity']) : '-' ?></td>
      <td class="<?= bz_td_class('right', 'state') ?> <?= $tone ?>"><?= $variance !== null ? ($variance > 0 ? '+' : '') . fmt_qty($variance) : '-' ?></td>
      <td class="<?= bz_td_class('muted') ?>">
        <?= e($p['notes'] ?? '') ?: '-' ?>
        <?php if (!empty($p['edit_reason'])): ?>
        <div class="mt-1.5">
          <?= bz_badge($p['edit_reason'], 'warning') ?>
          <?php if (!empty($p['edit_note'])): ?><p class="mt-1 text-sm text-ink-3"><?= e($p['edit_note']) ?></p><?php endif; ?>
        </div>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
