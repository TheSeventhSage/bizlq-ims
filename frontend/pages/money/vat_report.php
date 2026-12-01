<?php
$fromLbl = date('j M Y', strtotime($from));
$toLbl   = date('j M Y', strtotime($to));
$payable = $rep['net_payable'] >= 0;
$dateIn  = fn(string $n, string $v, string $label) => bz_input($n, ['type' => 'date', 'value' => $v, 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);
$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">' . $dateIn('from', $from, 'From date') . $dateIn('to', $to, 'To date') . '</form>';
$taxClasses = bz_button('Tax classes', ['href' => BASE_URL . '/tax_classes.php', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']);
$num = fn(string $v) => '<span class="tabular-nums">' . $v . '</span>';
$returnsLabel = 'Less tax on returns' . ($rep['returns_net'] ? ' (' . money($rep['returns_net']) . ' returned)' : '');
?>
<?= bz_page('VAT report', ['subtitle' => 'Output tax you charged, less input tax you paid.']) ?>

<div class="space-y-5">
  <?= bz_card_open(['pad' => false]) ?>
    <?= bz_toolbar($filterForm, $taxClasses) ?>
  <?= bz_card_close() ?>

  <section class="grid grid-cols-1 sm:grid-cols-3 gap-4" aria-label="VAT totals">
    <?= bz_stat([
        'title' => 'Net output tax', 'value' => money($rep['net_output_tax']), 'note' => 'Charged on sales',
        'side'  => bz_tip('The tax you charged customers, less the tax on anything they returned.'),
    ]) ?>
    <?= bz_stat([
        'title' => 'Input tax', 'value' => money($rep['input_tax']), 'note' => 'Paid on goods and expenses',
        'side'  => bz_tip('The tax you paid on goods you received and on expenses you can claim. You can claim it back.'),
    ]) ?>
    <?= bz_stat([
        'title' => $payable ? 'Net VAT payable' : 'Net VAT reclaimable', 'value' => money(abs($rep['net_payable'])),
        'note'  => $payable ? 'You owe this' : 'You can claim this back',
        'side'  => bz_tip('Net output tax minus input tax. If it is above zero you pay it; if below, you can reclaim it.'),
    ]) ?>
  </section>

  <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
    <?= bz_card_open(['title' => 'Output tax', 'note' => 'On sales', 'action' => bz_tip('Tax added to your sales, less the tax on returned goods.')]) ?>
      <?= bz_kv([
          ['Sales (net of tax)', $num(money($rep['sales_net']))],
          ['Tax charged on sales', $num(money($rep['output_tax']))],
          [$returnsLabel, $num('−' . money($rep['returns_tax']))],
          ['Net output tax', '<span class="font-semibold tabular-nums">' . money($rep['net_output_tax']) . '</span>'],
      ]) ?>
    <?= bz_card_close() ?>

    <?= bz_card_open(['title' => 'Input tax', 'note' => 'On goods and expenses', 'action' => bz_tip('Tax you paid on stock you received, and VAT on expenses marked as claimable, in this period.')]) ?>
      <?= bz_kv([
          ['Purchases received (net)', $num(money($rep['purchases_net']))],
          ['Tax on goods received', $num(money($rep['parts']['goods_tax']))],
          ['VAT on expenses', $num(money($rep['parts']['expense_tax']))],
          ['Input tax reclaimable', '<span class="font-semibold tabular-nums">' . money($rep['input_tax']) . '</span>'],
      ]) ?>
    <?= bz_card_close() ?>
  </div>

  <?= bz_card_open(['title' => $payable ? 'How the VAT payable adds up' : 'How the VAT reclaimable adds up', 'note' => $fromLbl . ' to ' . $toLbl, 'action' => bz_tip('Tax is recorded on each line at the moment of sale or purchase, so past figures never change when a rate changes.')]) ?>
    <p class="text-base text-ink-2">Net output tax <?= money($rep['net_output_tax']) ?> − Input tax <?= money($rep['input_tax']) ?> = <span class="font-semibold text-ink"><?= $payable ? 'Net VAT payable' : 'Net VAT reclaimable' ?> <?= money(abs($rep['net_payable'])) ?></span></p>
  <?= bz_card_close() ?>
</div>
