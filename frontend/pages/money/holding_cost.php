<?php
/** @var array $h @var array $periods @var string $period @var int $rate @var bool $canSettings */
$days = $h['days_of_stock'];
$daysText = $days === null ? 'No sales' : number_format($days, $days < 10 ? 1 : 0) . ' days';
$filters = '<form method="get" class="w-full sm:w-auto">'
    . bz_select('days', $periods, $period, ['aria-label' => 'Period', 'data-autosubmit' => true, 'class' => 'w-full sm:w-48']) . '</form>';
?>
<?= bz_page('Holding cost', ['subtitle' => 'What it costs to keep your stock.', 'actions' => $filters]) ?>
<div class="space-y-5">

  <?= bz_card_open() ?>
    <p class="text-base text-ink-2">Holding your stock costs about</p>
    <p class="mt-1 text-4xl font-bold text-ink tabular-nums"><?= money($h['monthly']) ?> <span class="text-lg font-medium text-ink-2">a month</span></p>
    <p class="mt-3 text-base text-ink-2">
      <?= $rate ?>% a year on <?= money($h['stock_value']) ?> of stock.
      <?= bz_tip('Money tied up, storage and risk of loss, as one yearly rate. Change it in Settings under Stock.') ?>
    </p>
    <?php if ($h['dead_monthly'] > 0): ?>
    <p class="mt-2 text-base text-warning-fg"><?= money($h['dead_monthly']) ?> of it is stock that did not sell in this period.</p>
    <?php endif; ?>
    <?php if ($canSettings): ?>
    <p class="mt-3"><?= bz_link('Change the rate', \Ims\Kernel\Urls::to('/settings') . '?s=stock') ?></p>
    <?php endif; ?>
  <?= bz_card_close() ?>

  <section class="grid grid-cols-1 sm:grid-cols-3 gap-4" aria-label="Summary">
    <?= bz_stat(['title' => 'Stock value', 'value' => money($h['stock_value']), 'note' => 'At cost price, today',
                 'side' => bz_tip('Quantity on hand times cost price, for every product.')]) ?>
    <?= bz_stat(['title' => 'Days of stock', 'value' => $daysText,
                 'note' => $h['turns'] !== null ? 'Sells through about ' . number_format($h['turns'], 1) . ' times a year' : 'Nothing sold in this period',
                 'side' => bz_tip('How long your stock lasts at this period\'s sales: average stock value ÷ cost of goods sold per day.')]) ?>
    <?= bz_stat(['title' => 'Lost stock', 'value' => money($h['losses']), 'note' => $h['found'] > 0 ? 'Found ' . html_entity_decode(money($h['found'])) . ' back' : 'Damaged, expired, missing',
                 'side' => bz_tip('Cost of stock removed by adjustments and counts in this period. Changes made before this was added are not included.')]) ?>
  </section>

  <?= bz_card_open(['title' => 'Losses by reason', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?php if (!$h['by_reason']): ?>
    <?= bz_empty('No stock lost in this period.') ?>
    <?php else: ?>
    <?= bz_table_open(['Reason', ['Times', 'right'], ['Cost', 'right']]) ?>
      <?php foreach ($h['by_reason'] as $r): ?>
      <tr class="<?= bz_tr_class() ?>">
        <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['label']) ?></td>
        <td class="<?= bz_td_class('right', 'sub') ?> text-ink-2"><?= number_format($r['count']) ?></td>
        <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($r['value']) ?></td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
    <?php endif; ?>
  <?= bz_card_close() ?>

  <?= bz_card_open(['title' => 'Slowest-moving stock', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?php if (!$h['slowest']): ?>
    <?= bz_empty('No stock on hand.') ?>
    <?php else: ?>
    <?= bz_table_open(['Product', ['In stock', 'right'], ['Value', 'right'], ['Lasts', 'right']]) ?>
      <?php foreach ($h['slowest'] as $r): ?>
      <tr class="<?= bz_tr_class() ?>">
        <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['name']) ?></td>
        <td class="<?= bz_td_class('right', 'sub') ?> text-ink-2"><?= fmt_qty($r['quantity']) ?></td>
        <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($r['value']) ?></td>
        <td class="<?= bz_td_class('right', 'state') ?>"><?= $r['days'] === null ? bz_badge('Not sold', 'warning') : number_format($r['days'], 0) . ' days' ?></td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
    <?php endif; ?>
  <?= bz_card_close() ?>

</div>
