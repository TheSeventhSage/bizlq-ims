<?php
// One return: details, refunded lines and totals.
/** @var array $ret */
/** @var array $lines */
$credit = $ret['refund_method'] === 'credit_note';
$row    = 'px-4 sm:px-5 py-2.5';
$saleLink = '<a href="' . BASE_URL . '/sales.php?action=view&amp;id=' . (int)$ret['sale_id'] . '" class="font-semibold text-primary-strong hover:underline">Sale #' . (int)$ret['sale_id'] . '</a>';
?>
<?= bz_page('Return #' . (int)$ret['id'], ['subtitle' => date('j M Y', strtotime($ret['return_date'])), 'back' => [BASE_URL . '/returns.php', 'Back to Returns']]) ?>

<div class="grid grid-cols-1 xl:grid-cols-3 gap-5 items-start">
  <?= bz_card_open(['title' => 'Items returned', 'pad' => false, 'class' => 'xl:col-span-2 overflow-hidden']) ?>
    <?= bz_table_open(['Product', ['Qty', 'right'], ['Net', 'right'], ['Tax', 'right']]) ?>
      <?php foreach ($lines as $l): ?>
      <tr>
        <td class="<?= bz_td_class('', 'title') ?>"><?= e($l['product_name']) ?></td>
        <td class="<?= bz_td_class('right') ?> text-ink-2"><?= fmt_qty($l['quantity']) ?> <?= e($l['unit']) ?></td>
        <td class="<?= bz_td_class('right') ?> text-ink"><?= money($l['line_net']) ?></td>
        <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money($l['tax_amount']) ?></td>
      </tr>
      <?php endforeach; ?>
    <?php ob_start(); ?>
      <tr class="font-semibold text-ink">
        <td colspan="2" class="<?= $row ?>">Refunded</td>
        <td class="<?= $row ?> text-right tabular-nums"><?= money($ret['refund_net']) ?></td>
        <td class="<?= $row ?> text-right tabular-nums"><?= money($ret['refund_tax']) ?></td>
      </tr>
      <tr class="font-semibold text-ink border-t border-line">
        <td colspan="3" class="<?= $row ?>">Total refund (gross)</td>
        <td class="<?= $row ?> text-right tabular-nums text-danger-fg"><?= money($ret['refund_gross']) ?></td>
      </tr>
    <?= bz_table_close(ob_get_clean()) ?>
  <?= bz_card_close() ?>

  <?= bz_card_open(['title' => 'Details']) ?>
    <?= bz_kv([
        ['Refund', bz_badge($credit ? 'Credit note' : 'Cash refund', $credit ? 'info' : 'success')],
        ['Date', e(date('j M Y', strtotime($ret['return_date'])))],
        ['Against', $saleLink],
        ['Customer', $ret['customer_name'] ? e($ret['customer_name']) : ''],
        ['Reason', $ret['reason'] ? e($ret['reason']) : ''],
    ]) ?>
  <?= bz_card_close() ?>
</div>
