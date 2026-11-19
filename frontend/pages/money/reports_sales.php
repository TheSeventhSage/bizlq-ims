<?php
$done    = array_filter($data, fn($r) => $r['status'] === 'completed');
$revenue = array_sum(array_column($done, 'revenue'));
$cost    = array_sum(array_column($done, 'cogs'));
$profit  = array_sum(array_column($done, 'gross_profit'));
$nDone   = count($done);
$fromTxt = date('j M Y', strtotime($from));
$toTxt   = date('j M Y', strtotime($to));
?>
<?= bz_page('Sales report', ['subtitle' => $fromTxt . ' to ' . $toTxt]) ?>
<?php require __DIR__ . '/reports_head.php'; ?>

<?php if ($data): ?>
<section class="mb-5 grid grid-cols-2 lg:grid-cols-4 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => 'Sales total', 'value' => money($revenue), 'note' => 'Completed sales only', 'side' => bz_tip('What customers paid for completed sales in these dates, after any refunds. Voided sales are left out.')]) ?>
  <?= bz_stat(['title' => 'Cost of goods', 'value' => money($cost), 'note' => 'What the items cost you', 'side' => bz_tip('The cost price of the items you sold, taken from when they were bought.')]) ?>
  <?= bz_stat(['title' => 'Profit', 'value' => '<span class="' . bz_sign_class((float)$profit) . '">' . money($profit) . '</span>', 'note' => 'Sales ' . money($revenue) . ' − Cost of goods ' . money($cost) . ' = Profit ' . money($profit), 'side' => bz_tip('Sales total minus cost of goods. Running costs such as rent are not taken off here.')]) ?>
  <?= bz_stat(['title' => 'Sales made', 'value' => number_format($nDone), 'note' => $nDone === count($data) ? 'None voided' : number_format(count($data) - $nDone) . ' voided']) ?>
</section>
<?php endif; ?>

<?= bz_card_open(['title' => 'Sales', 'note' => count($data) >= 500 ? 'Latest 500 shown. Export has them all.' : '', 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$data): ?>
  <?= bz_empty('No sales in these dates.') ?>
  <?php else: ?>
  <?= bz_table_open(['Sale', 'Date', 'Products', ['Sales total', 'right'], ['Cost of goods', 'right'], ['Profit', 'right'], 'Status']) ?>
    <?php foreach ($data as $r): $ok = $r['status'] === 'completed'; $href = BASE_URL . '/sales.php?action=view&amp;id=' . (int)$r['id']; ?>
    <tr class="<?= bz_tr_class() ?> cursor-pointer<?= $ok ? '' : ' opacity-60' ?>" data-href="<?= $href ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= $href ?>" class="font-semibold text-primary-strong hover:underline">#<?= (int)$r['id'] ?></a></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y', strtotime($r['sale_date'])) ?></td>
      <td class="<?= bz_td_class('muted') ?> text-sm sm:min-w-[12rem]"><?= e($r['products']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money((int)$r['revenue']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money((int)$r['cogs']) ?></td>
      <td class="<?= bz_td_class('right') ?> <?= bz_sign_class((float)$r['gross_profit']) ?>"><?= money((int)$r['gross_profit']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($ok ? 'Completed' : 'Voided', $ok ? 'success' : 'danger') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
