<?php
// Reorder suggestions with the auto-draft action.
$draft = '';
if ($draftable > 0) {
    $draft = '<form method="POST" class="flex-1 sm:flex-none" data-confirm="' . e('Draft purchase orders for ' . $draftable . ' product(s), grouped by supplier?') . '">'
        . CSRF::field() . '<input type="hidden" name="action" value="autodraft">'
        . bz_button('Auto-draft POs (' . $draftable . ')', ['type' => 'submit', 'class' => 'w-full'])
        . '</form>';
}
$count = '<p class="flex-1 text-base text-ink-2">' . count($suggestions) . (count($suggestions) === 1 ? ' product' : ' products') . ' to reorder</p>';
?>
<?= bz_page('Reorder planning', ['subtitle' => 'Suggestions from reorder levels and 30-day sales velocity.']) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($count, $draft) ?>
  <?php if (!$suggestions): ?>
  <?= bz_empty('Nothing needs reordering.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', ['On hand', 'right'], ['Reorder at', 'right'], ['Avg/day', 'right'], 'Why', ['Suggested', 'right'], 'Supplier']) ?>
    <?php foreach ($suggestions as $s): $urgent = str_starts_with($s['reason'], 'At/below'); ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?> [overflow-wrap:anywhere]"><?= e($s['name']) ?></td>
      <td class="<?= bz_td_class('right') ?> <?= $s['current_qty'] <= 0 ? 'text-danger-fg font-semibold' : 'text-ink' ?>"><?= fmt_qty($s['current_qty']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= number_format($s['reorder_level'], 2) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= number_format($s['avg_daily'], 2) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($s['reason'], $urgent ? 'danger' : 'warning') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= fmt_qty($s['suggested_qty']) ?> <span class="text-sm font-normal text-ink-3"><?= e($s['unit']) ?></span></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= $s['supplier_name'] ? e($s['supplier_name']) : '<span class="text-warning-fg">none - set on a PO</span>' ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
<p class="mt-3 text-sm text-ink-3">Auto-draft groups suggested lines by each product's most-recent supplier into draft POs you can review and send.</p>
