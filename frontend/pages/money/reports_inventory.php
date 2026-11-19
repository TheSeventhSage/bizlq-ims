<?php
$value = array_sum(array_column($data, 'inventory_value'));
$count = array_count_values(array_column($data, 'stock_status'));
$tone  = ['OK' => ['In stock', 'success'], 'Low' => ['Low', 'warning'], 'Out of Stock' => ['Out of stock', 'danger']];
?>
<?= bz_page('Inventory report', ['subtitle' => 'Stock on hand today.']) ?>
<?php require __DIR__ . '/reports_head.php'; ?>

<?php if ($data): ?>
<section class="mb-5 grid grid-cols-2 lg:grid-cols-4 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => 'Stock value', 'value' => money($value), 'note' => number_format(count($data)) . ' products', 'side' => bz_tip('Quantity on hand times cost price, added up for every product.')]) ?>
  <?= bz_stat(['title' => 'In stock', 'value' => number_format($count['OK'] ?? 0), 'note' => 'products']) ?>
  <?= bz_stat(['title' => 'Low', 'value' => number_format($count['Low'] ?? 0), 'note' => 'products', 'side' => bz_tip('Quantity is at or below the reorder level set for the product.')]) ?>
  <?= bz_stat(['title' => 'Out of stock', 'value' => number_format($count['Out of Stock'] ?? 0), 'note' => 'products']) ?>
</section>
<?php endif; ?>

<?= bz_card_open(['title' => 'Stock by product', 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$data): ?>
  <?= bz_empty('No products to show yet.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', 'Category', ['In stock', 'right'], ['Cost price', 'right'], ['Selling price', 'right'], ['Stock value', 'right'], 'Status']) ?>
    <?php foreach ($data as $r): [$label, $t] = $tone[$r['stock_status']] ?? [$r['stock_status'], 'neutral']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($r['category']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= fmt_qty($r['quantity']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money((int)$r['cost_price']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money((int)$r['selling_price']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money((int)$r['inventory_value']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($label, $t) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
