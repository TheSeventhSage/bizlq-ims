<?php
// Where one product was received, and from which vendor.
$inventoryUrl = BASE_URL . '/inventory.php';
$vendorRows   = [];
foreach ($vendors as $vname => $vqty) $vendorRows[] = [(string)$vname, '<span class="tabular-nums">' . fmt_qty($vqty) . ' ' . e($product['unit']) . '</span>'];
$heads = ['Vendor', 'Received', ['Quantity', 'right']];
if ($canMoney) { $heads[] = ['Unit cost', 'right']; $heads[] = ['Total', 'right']; }
$heads[] = 'Reference';
?>
<?= bz_page('Purchase history', ['subtitle' => $product['name'], 'back' => [$inventoryUrl, 'Back to stock']]) ?>

<?php if (empty($history)): ?>
<?= bz_card_open(['pad' => false]) ?>
  <?= bz_empty('No purchases yet. Receive this product through Purchasing to see its vendors here.') ?>
<?= bz_card_close() ?>
<?php else: ?>
<section class="mb-4 grid grid-cols-2 lg:grid-cols-3 gap-4" aria-label="Summary">
  <?= bz_stat(['title' => count($vendors) === 1 ? 'Vendor' : 'Vendors', 'value' => number_format(count($vendors))]) ?>
  <?= bz_stat(['title' => 'Total received', 'value' => number_format($totalQty, 2) . ' ' . e($product['unit'])]) ?>
  <?php if ($canMoney): ?><div class="col-span-2 lg:col-span-1"><?= bz_stat(['title' => 'Total spent', 'value' => money((int)$totalSpent)]) ?></div><?php endif; ?>
</section>

<?php if (count($vendorRows) > 1): ?>
<?= bz_card_open(['title' => 'By vendor', 'class' => 'mb-4 max-w-xl']) ?>
  <?= bz_kv($vendorRows) ?>
<?= bz_card_close() ?>
<?php endif; ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_table_open($heads) ?>
    <?php foreach ($history as $h): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($h['supplier_name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= date('j M Y, g:i a', strtotime($h['received_at'])) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= fmt_qty($h['quantity']) ?></td>
      <?php if ($canMoney): ?>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money((int)$h['unit_cost']) ?></td>
      <td class="<?= bz_td_class('right') ?> font-semibold text-ink"><?= money((int)$h['line_total']) ?></td>
      <?php endif; ?>
      <td class="<?= bz_td_class('muted') ?> text-sm whitespace-nowrap">PO #<?= (int)$h['po_id'] ?> · GRN #<?= (int)$h['grn_id'] ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
<?= bz_card_close() ?>
<?php endif; ?>
