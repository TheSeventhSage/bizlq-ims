<?php
// Aged receivables by customer, bucketed by days past due.
/** @var array $aged */
$none = '<span class="text-ink-3">-</span>';
$cell = fn($v): string => $v ? money($v) : $none;
?>
<?= bz_page('Aged receivables', ['subtitle' => 'Outstanding balances bucketed by days past due.', 'back' => [BASE_URL . '/invoices.php', 'Back to Invoices']]) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$aged['by_customer']): ?>
  <?= bz_empty('No outstanding receivables.') ?>
  <?php else: $t = $aged['totals']; ?>
  <?= bz_table_open(['Customer', ['Current', 'right'], ['1–30', 'right'], ['31–60', 'right'], ['61–90', 'right'], ['90+', 'right'], ['Total', 'right']]) ?>
    <?php foreach ($aged['by_customer'] as $row): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($row['name']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= $cell($row['current']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= $cell($row['d30']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= $cell($row['d60']) ?></td>
      <td class="<?= bz_td_class('right') ?> <?= $row['d90'] ? 'text-warning-fg' : '' ?>"><?= $cell($row['d90']) ?></td>
      <td class="<?= bz_td_class('right') ?> <?= $row['d90plus'] ? 'font-medium text-danger-fg' : '' ?>"><?= $cell($row['d90plus']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($row['total']) ?></td>
    </tr>
    <?php endforeach; ?>
    <?php ob_start(); ?>
      <tr>
        <td class="px-4 sm:px-5 py-3">All customers</td>
        <?php foreach (['current', 'd30', 'd60', 'd90', 'd90plus', 'total'] as $k): ?>
        <td class="px-4 sm:px-5 py-3 text-right tabular-nums whitespace-nowrap"><?= money($t[$k]) ?></td>
        <?php endforeach; ?>
      </tr>
    <?= bz_table_close(ob_get_clean()) ?>
  <?php endif; ?>
<?= bz_card_close() ?>
