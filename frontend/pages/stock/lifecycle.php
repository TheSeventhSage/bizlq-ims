<?php
// One product's lifecycle: figures, day-by-day timeline, recent stock changes.
$tl    = $timeline['pagination'];
$days  = $timeline['data'];
$unit  = $product['unit'];
$fig   = fn($v) => e(number_format((float)$v, 2));
$stat  = fn(string $title, string $value, string $tip = '') => bz_stat(['title' => $title, 'value' => $value, 'side' => $tip !== '' ? bz_tip($tip) : '']);

?>
<?= bz_page('Product lifecycle', ['subtitle' => $product['name'], 'back' => [BASE_URL . '/product_lifecycle.php', 'Choose another product']]) ?>

<?= bz_card_open(['title' => $product['name'], 'note' => $product['category_name'] . ' · ' . $unit, 'class' => 'mb-4 max-w-2xl']) ?>
  <?= bz_kv([
      ['Cost', (money((int)$product['cost_price']))],
      ['Price', (money((int)$product['selling_price']))],
      ['Margin', '<span class="font-semibold ' . bz_sign_class((float)$margin) . '">' . e((string)$margin) . '%</span>'],
      ['First stocked', e(date('j M Y', strtotime($sum['firstStocked'])))],
  ]) ?>
<?= bz_card_close() ?>

<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
  <?= $stat('Current stock', e(fmt_qty($sum['currentQty']) . ' ' . $unit)) ?>
  <?= $stat('Total units stocked', $fig($sum['totalStocked']), 'Everything that was ever added to this product.') ?>
  <?= $stat('Total units sold', $fig($sum['totalSold']), 'Units on completed sales. Voided sales are left out.') ?>
  <?= $stat('Average daily sales', $fig($sum['avgDailySales']), 'Total units sold divided by the days since the product was added.') ?>
</div>
<div class="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-4">
  <?= $stat('Total revenue', (money((int)$sum['revenue']))) ?>
  <?= $stat('Cost of goods', (money((int)$sum['cogs'])), 'What the units you sold cost you.') ?>
  <?= $stat('Gross profit', (money((int)$sum['grossProfit'])), 'Revenue minus cost of goods.') ?>
  <?= $stat('Projected stock-out', $sum['daysToStockOut'] === null ? '∞' : (int)$sum['daysToStockOut'] . ' days', 'Days until stock runs out if sales continue at the average daily rate.') ?>
</div>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden mb-4', 'title' => 'Day-by-day timeline']) ?>
  <?php if (empty($days)): ?>
  <?= bz_empty('No day records yet for this product.') ?>
  <?php else: ?>
  <?= bz_table_open(['Date', ['Opening qty', 'right'], ['Units sold', 'right'], ['Adjustments', 'right'], ['Closing qty', 'right'], ['Variance', 'right']]) ?>
    <?php foreach ($days as $d):
        $var  = $d['variance'] === null ? null : (float)$d['variance'];
        $tone = $var === null || $var == 0 ? 'neutral' : ($var > 0 ? 'success' : 'danger');
    ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?> whitespace-nowrap"><?= e(date('j M Y', strtotime($d['date']))) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= fmt_qty((float)$d['opening_qty']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-danger-fg"><?= number_format((float)$d['units_sold'], 2) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= number_format((float)$d['adjustments'], 2) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= $d['closing_qty'] !== null ? fmt_qty((float)$d['closing_qty']) : '-' ?></td>
      <td class="<?= bz_td_class('right', 'state') ?>"><?= $var === null ? '<span class="text-ink-3">-</span>' : bz_badge(($var > 0 ? '+' : '') . fmt_qty($var), $tone) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($tl, $tlBase, 'days', 'p') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden', 'title' => 'Recent stock changes', 'action' => bz_link('Full history', BASE_URL . '/inventory.php?movements=' . $productId)]) ?>
  <?php if (empty($moves['data'])): ?>
  <?= bz_empty('No stock changes yet for this product.') ?>
  <?php else: ?>
  <?= bz_table_open(['Date and time', 'Type', ['Qty change', 'right'], 'Notes']) ?>
    <?php foreach ($moves['data'] as $m):
        $parsed = parseMovementNotes($m['notes'] ?? '');
        $in     = $m['quantity'] >= 0;
        $when   = strtotime($m['created_at']);
    ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?> whitespace-nowrap"><?= e(date('j M Y, H:i', $when)) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><span class="inline-flex items-center h-7 px-2.5 rounded-md text-sm font-medium whitespace-nowrap <?= movementBadge($m['movement_type']) ?>"><?= e(InventoryModel::typeLabel($m['movement_type'])) ?></span></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold <?= $in ? 'text-success-fg' : 'text-danger-fg' ?>"><?= ($in ? '+' : '') . fmt_qty($m['quantity']) ?></td>
      <td class="<?= bz_td_class('muted') ?>">
        <?php if ($parsed['reason']): ?><?= bz_badge($parsed['reason'], 'warning') ?> <?php endif; ?>
        <?= e($parsed['text']) ?>
      </td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
