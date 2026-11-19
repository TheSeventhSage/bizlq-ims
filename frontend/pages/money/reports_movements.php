<?php
$in  = 0.0;
$out = 0.0;
foreach ($data as $r) { $q = (float)$r['quantity']; if ($q >= 0) $in += $q; else $out += -$q; }
$net   = $in - $out;
$netTx = ($net > 0 ? '+' : ($net < 0 ? '−' : '')) . fmt_qty(abs($net));
$types = [
    'sale' => 'Sale', 'void' => 'Sale voided', 'adjustment' => 'Adjustment', 'opening' => 'Opening count', 'closing' => 'Closing count',
    'opening_count' => 'Opening count', 'closing_adjustment' => 'Closing adjustment', 'cycle_count' => 'Stock count',
    'reversal' => 'Reversal', 'purchase' => 'Purchase received', 'return' => 'Customer return', 'transfer' => 'Transfer',
];
?>
<?= bz_page('Stock changes report', ['subtitle' => date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to))]) ?>
<?php require __DIR__ . '/reports_head.php'; ?>

<?php if ($data): ?>
<section class="mb-5 grid grid-cols-2 lg:grid-cols-4 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => 'Stock in', 'value' => fmt_qty($in), 'note' => 'Units added', 'side' => bz_tip('Everything that added stock: purchases, returns, counts that found extra.')]) ?>
  <?= bz_stat(['title' => 'Stock out', 'value' => fmt_qty($out), 'note' => 'Units removed', 'side' => bz_tip('Everything that took stock away: sales, transfers out, counts that found less.')]) ?>
  <?= bz_stat(['title' => 'Net change', 'value' => $netTx, 'note' => 'Received ' . fmt_qty($in) . ' − Removed ' . fmt_qty($out) . ' = Net change ' . $netTx, 'side' => bz_tip('Stock in minus stock out, across all products in these dates.')]) ?>
  <?= bz_stat(['title' => 'Entries', 'value' => number_format(count($data)), 'note' => 'In these dates']) ?>
</section>
<?php endif; ?>

<?= bz_card_open(['title' => 'Stock changes', 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$data): ?>
  <?= bz_empty('No stock changes in these dates.') ?>
  <?php else: ?>
  <?= bz_table_open(['Date', 'Product', 'Type', ['Quantity', 'right'], 'Notes']) ?>
    <?php foreach ($data as $r): $q = (float)$r['quantity']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y, g:i a', strtotime($r['created_at'])) ?></td>
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['product']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($types[$r['movement_type']] ?? (string)$r['movement_type'], 'neutral') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold <?= $q >= 0 ? 'text-success-fg' : 'text-danger-fg' ?>"><?= ($q >= 0 ? '+' : '') . fmt_qty($q) ?></td>
      <td class="<?= bz_td_class('muted') ?> text-sm"><?= e($r['notes'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
