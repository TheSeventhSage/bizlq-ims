<?php
// Units, SKU and barcodes for one product.
/** @var array $products */
/** @var array|null $product */
/** @var int $pid */
/** @var array $uoms */
/** @var array $barcodes */
/** @var bool $batchOn */
$unitsUrl = BASE_URL . '/product_units.php';
$pick = [];
foreach ($products as $p) $pick[(int)$p['id']] = $p['name'] . ' (' . $p['unit'] . ')';
$hidden = fn(string $action) => CSRF::field() . '<input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="product_id" value="' . (int)$pid . '">';
?>
<?= bz_page('Units & barcodes', ['subtitle' => 'Define pack sizes, SKUs and scannable barcodes per product.']) ?>

<div class="max-w-3xl space-y-4">
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar('<form method="GET" class="w-full">'
      . bz_field('Product', bz_select('product', ['' => 'Choose a product…'] + $pick, $pid ?: '', ['id' => 'pu_product', 'data-autosubmit' => true]), ['for' => 'pu_product'])
      . '</form>') ?>
  <?php if (!$product): ?>
  <?= bz_empty('Select a product to manage its units and barcodes.') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if ($product): ?>
<?= bz_card_open(['title' => 'Identity', 'note' => 'Base unit is ' . $product['unit'] . ' - all stock is counted in this unit.']) ?>
  <form method="POST" class="space-y-4">
    <?= $hidden('save_identity') ?>
    <?= bz_field('SKU', bz_input('sku', ['id' => 'pu_sku', 'value' => $product['sku'] ?? '', 'maxlength' => 64, 'placeholder' => 'e.g. COKE-50CL']), ['for' => 'pu_sku']) ?>
    <?php if ($batchOn): ?>
    <?= bz_toggle('is_batch_tracked', 'Track batches & expiry', ['checked' => (bool)(int)($product['is_batch_tracked'] ?? 0)]) ?>
    <?php endif; ?>
    <div class="flex sm:justify-end"><?= bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?></div>
  </form>
<?= bz_card_close() ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden', 'title' => 'Alternate units',
    'note' => 'A pack size expressed in base units. E.g. 1 Carton = 12 ' . $product['unit'] . '.',
    'action' => bz_button('Add unit', ['variant' => 'secondary', 'icon' => 'plus', 'attrs' => bz_sheet_trigger('unit-add')])]) ?>
  <?= bz_table_open(['Unit', '1 unit =', '']) ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($product['unit']) ?> <span class="text-sm font-normal text-ink-3">(base)</span></td>
      <td class="<?= bz_td_class('muted', 'value') ?>">1 <?= e($product['unit']) ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"></td>
    </tr>
    <?php foreach ($uoms as $u): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($u['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'value') ?>"><?= rtrim(rtrim(number_format((float)$u['factor'], 4), '0'), '.') ?> <?= e($product['unit']) ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_post('Remove', $unitsUrl, ['action' => 'del_uom', 'product_id' => $pid, 'uom_id' => (int)$u['id']], ['confirm' => 'Remove this unit?', 'danger' => true]),
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
<?= bz_card_close() ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden', 'title' => 'Barcodes',
    'note' => 'Scanned at the till to add this product. A barcode may map to a pack unit.',
    'action' => bz_button('Add barcode', ['variant' => 'secondary', 'icon' => 'plus', 'attrs' => bz_sheet_trigger('barcode-add')])]) ?>
  <?php if (!$barcodes): ?>
  <?= bz_empty('No barcodes yet.') ?>
  <?php else: ?>
  <?= bz_table_open(['Barcode', 'Sells as', '']) ?>
    <?php foreach ($barcodes as $b): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?> font-mono"><?= e($b['barcode']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= $b['uom_name'] ? e($b['uom_name']) : e($product['unit']) . ' (base)' ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_post('Remove', $unitsUrl, ['action' => 'del_barcode', 'product_id' => $pid, 'barcode_id' => (int)$b['id']], ['danger' => true]),
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>
<?php endif; ?>
</div>

<?php if ($product): ?>
<?= bz_sheet_open('unit-add', 'Add a unit') ?>
  <form method="POST" id="unit-add-f" class="space-y-4">
    <?= $hidden('add_uom') ?>
    <?= bz_field('Unit name', bz_input('name', ['id' => 'pu_uname', 'required' => true, 'maxlength' => 50, 'placeholder' => 'Carton']), ['for' => 'pu_uname']) ?>
    <?= bz_field('= how many ' . $product['unit'], bz_input('factor', ['id' => 'pu_factor', 'type' => 'number', 'step' => '1', 'min' => '2', 'required' => true, 'placeholder' => '12', 'inputmode' => 'numeric', 'class' => 'text-right tabular-nums']), ['for' => 'pu_factor']) ?>
  </form>
<?= bz_sheet_close(bz_button('Add unit', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="unit-add-f"'])) ?>

<?= bz_sheet_open('barcode-add', 'Add a barcode') ?>
  <form method="POST" id="barcode-add-f" class="space-y-4">
    <?= $hidden('add_barcode') ?>
    <?= bz_field('Barcode', bz_input('barcode', ['id' => 'pu_code', 'required' => true, 'maxlength' => 64, 'placeholder' => 'Scan or type', 'class' => 'font-mono']), ['for' => 'pu_code']) ?>
    <?= bz_field('Sells as', bz_select('uom_id', ['' => $product['unit'] . ' (base)'] + array_column($uoms, 'name', 'id'), '', ['id' => 'pu_sells']), ['for' => 'pu_sells']) ?>
  </form>
<?= bz_sheet_close(bz_button('Add barcode', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="barcode-add-f"'])) ?>
<?php endif; ?>
