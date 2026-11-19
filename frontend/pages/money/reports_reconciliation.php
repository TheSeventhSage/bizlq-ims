<?php
$countedRows = array_filter($data, fn($r) => $r['closing_qty'] !== null);
$expected = array_sum(array_map(fn($r) => (float)$r['expected_qty'], $countedRows));
$counted  = array_sum(array_map(fn($r) => (float)$r['closing_qty'], $countedRows));
$diff     = $counted - $expected;
$diffTx   = ($diff > 0 ? '+' : ($diff < 0 ? '−' : '')) . fmt_qty(abs($diff));
$off      = count(array_filter($data, fn($r) => (float)$r['variance'] != 0));
$dayTxt   = date('j M Y', strtotime($reconcDate));
?>
<?= bz_page('Stock count check', ['subtitle' => $dayTxt]) ?>
<?php require __DIR__ . '/reports_head.php'; ?>

<?php if ($data): ?>
<section class="mb-5 grid grid-cols-2 lg:grid-cols-4 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => 'Expected', 'value' => fmt_qty($expected), 'note' => 'Units on the shelf', 'side' => bz_tip('What the records say should be in stock at closing: the opening count plus what came in, minus what went out.')]) ?>
  <?= bz_stat(['title' => 'Counted', 'value' => fmt_qty($counted), 'note' => 'Units you counted', 'side' => bz_tip('The physical count entered at closing.')]) ?>
  <?= bz_stat(['title' => 'Difference', 'value' => $diffTx, 'note' => 'Counted ' . fmt_qty($counted) . ' − Expected ' . fmt_qty($expected) . ' = ' . $diffTx, 'side' => bz_tip('Counted minus expected. A minus means stock is missing; a plus means there is more than the records show.')]) ?>
  <?= bz_stat(['title' => 'Products off', 'value' => number_format($off), 'note' => 'of ' . number_format(count($countedRows)) . ' counted']) ?>
</section>
<?php endif; ?>

<?= bz_card_open(['title' => 'Count by product', 'note' => 'Difference = Counted − Expected', 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$data): ?>
  <?= bz_empty('No products to check for this date.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', ['Opening', 'right'], ['Expected', 'right'], ['Counted', 'right'], ['Difference', 'right'], 'Notes']) ?>
    <?php foreach ($data as $r): $v = (float)$r['variance']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['name']) ?> <span class="text-sm font-normal text-ink-3"><?= e($r['unit']) ?></span></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= fmt_qty($r['opening_qty']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= fmt_qty($r['expected_qty']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= $r['closing_qty'] === null ? '<span class="text-ink-3">Not counted</span>' : fmt_qty($r['closing_qty']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold <?= $v > 0 ? 'text-success-fg' : ($v < 0 ? 'text-danger-fg' : 'text-ink-3') ?>"><?= ($v > 0 ? '+' : '') . fmt_qty($r['variance']) ?></td>
      <td class="<?= bz_td_class('muted', 'state') ?> text-sm"><?= e($r['notes'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
