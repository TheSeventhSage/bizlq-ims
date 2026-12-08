<?php
// Stock list: search, filters, adjust sheet, history and purchases.
$inventoryUrl = BASE_URL . '/inventory.php';
$statusNames  = ['Out of Stock' => 'Out of stock', 'Low' => 'Low', 'In Stock' => 'In stock'];
$filtered     = $listFilters['search'] !== '' || $listFilters['status'] !== '' || $listFilters['category'];
$adjLocs      = Tier::feature('locations') ? Permission::filterLocations(LocationModel::all(null, true)) : [];
$locRestrict  = Permission::allowedLocationIds() !== null;
$showLocs     = count($adjLocs) > 1 || ($locRestrict && $adjLocs);

$filters = '<form method="get" action="' . e($inventoryUrl) . '" class="flex flex-1 flex-wrap gap-3 min-w-0">'
    . bz_search('inv_q', 'Search products', ['name' => 'q', 'value' => $listFilters['search']])
    . bz_select('category', [0 => 'All categories'] + array_column($cats, 'name', 'id'), $listFilters['category'], ['aria-label' => 'Category', 'data-autosubmit' => true, 'class' => 'w-full sm:w-48'])
    . bz_select('status', ['' => 'All stock', 'ok' => 'In stock', 'low' => 'Low', 'out' => 'Out of stock'], $listFilters['status'], ['aria-label' => 'Stock level', 'data-autosubmit' => true, 'class' => 'w-full sm:w-40'])
    . '</form>';
$actions = ($hasSerials ? bz_button('Find a serial', ['href' => BASE_URL . '/serials.php', 'variant' => 'secondary', 'icon' => 'search', 'class' => 'flex-1 sm:flex-none']) : '')
    . bz_button('Export', ['href' => $exportUrl, 'variant' => 'secondary', 'icon' => 'download', 'class' => 'flex-1 sm:flex-none']);

$heads = ['Product', 'Category', ['Quantity', 'right']];
if ($canMoney) { $heads[] = ['Cost price', 'right']; $heads[] = ['Inventory value', 'right']; }
$heads[] = 'Status';
$heads[] = '';
?>
<?= bz_page('Stock', ['subtitle' => number_format($pg['total']) . ((int)$pg['total'] === 1 ? ' product' : ' products')]) ?>

<div x-data="inventoryAdjust" data-onhand="<?= $inventoryUrl ?>?ajax=onhand">

<?php if ($canMoney): ?>
<div class="mb-4 sm:max-w-xs">
  <?= bz_stat(['title' => 'Total inventory value', 'value' => money((int)$total), 'side' => bz_tip('Cost price times quantity, added up for every product.')]) ?>
</div>
<?php endif; ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filters, $actions) ?>
  <?php if (empty($items)): ?>
  <?= $filtered
      ? bz_empty('No products match these filters.', bz_button('Clear filters', ['href' => $inventoryUrl, 'variant' => 'secondary']))
      : bz_empty('No products yet.') ?>
  <?php else: ?>
  <?= bz_table_open($heads) ?>
    <?php foreach ($items as $item):
        $tone = $item['stock_status'] === 'Out of Stock' ? 'danger' : ($item['stock_status'] === 'Low' ? 'warning' : 'success');
        $pid  = (int)$item['product_id'];
        $adjustAttrs = 'data-adjust="' . $pid . '" data-name="' . e($item['name']) . '" data-qty="' . e(fmt_qty($item['quantity'], false)) . '" '
            . '@click="openAdjust(' . $pid . ', ' . htmlspecialchars(json_encode($item['name']), ENT_QUOTES) . ', ' . htmlspecialchars(json_encode(fmt_qty($item['quantity'], false)), ENT_QUOTES) . ')"';
    ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?> [overflow-wrap:anywhere]"><?= e($item['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($item['category_name']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> <?= $item['quantity'] <= $item['reorder_level'] ? 'text-warning-fg font-semibold' : 'text-ink' ?>"><?= fmt_qty($item['quantity']) ?> <span class="text-sm font-normal text-ink-3"><?= e($item['unit']) ?></span></td>
      <?php if ($canMoney): ?>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money((int)$item['cost_price']) ?></td>
      <td class="<?= bz_td_class('right') ?> font-semibold text-ink"><?= money((int)$item['inventory_value']) ?></td>
      <?php endif; ?>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($statusNames[$item['stock_status']] ?? (string)$item['stock_status'], $tone) ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_button('Adjust', $adjustAttrs),
          bz_menu_link('History', '?movements=' . $pid),
          $showPurchases ? bz_menu_link('Purchases', '?purchases=' . $pid) : '',
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'products') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?= bz_sheet_open('stock-adjust', 'Adjust stock') ?>
  <form method="POST" id="stock-adjust-f" class="space-y-4">
    <?= CSRF::field() ?>
    <input type="hidden" name="product_id" :value="adjust.id">
    <input type="hidden" name="seen" :value="adjust.current">
    <p class="text-base font-semibold text-ink [overflow-wrap:anywhere]" x-text="adjust.name"></p>
    <?php if ($showLocs):
        $locOpts = $locRestrict ? [] : ['' => 'Main location (default)'];
        foreach ($adjLocs as $l) {
            if ($l['is_main'] && !$locRestrict) continue;
            $locOpts[(int)$l['id']] = $l['name'];
        } ?>
    <?= bz_field('Location', bz_select('location_id', $locOpts, null, ['id' => 'adj_loc', 'x-model' => 'adjust.loc', '@change' => 'loadStock()']), ['for' => 'adj_loc', 'hint' => 'Where the stock was added or removed.']) ?>
    <?php endif; ?>
    <p class="text-base text-ink-2">Stock now <strong class="text-ink tabular-nums" x-text="adjust.current"></strong></p>
    <?= bz_field('New stock quantity', bz_input('count', ['id' => 'adj_count', 'type' => 'number', 'step' => '0.0001', 'min' => '0', 'inputmode' => 'decimal', 'required' => true, 'x-model' => 'adjust.qty', 'x-ref' => 'adjQty', 'class' => 'tabular-nums']), ['for' => 'adj_count', 'hint' => 'Type what you have now. Sales made meanwhile are kept.']) ?>
    <p class="text-base" :class="changeClass()" x-text="changeText()"></p>
    <fieldset x-show="isLoss()" x-cloak><legend class="text-base font-medium text-ink mb-2">Why is stock lower?</legend>
    <div class="grid grid-cols-2 gap-px rounded-lg border border-line overflow-hidden bg-line">
      <label class="relative"><input type="radio" name="reason" value="damaged" x-model="adjust.reason" class="peer sr-only"><span class="flex items-center justify-center h-11 px-2 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary">Damaged</span></label>
      <label class="relative"><input type="radio" name="reason" value="expired" x-model="adjust.reason" class="peer sr-only"><span class="flex items-center justify-center h-11 px-2 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary">Expired</span></label>
      <label class="relative"><input type="radio" name="reason" value="missing" x-model="adjust.reason" class="peer sr-only"><span class="flex items-center justify-center h-11 px-2 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary">Missing or theft</span></label>
      <label class="relative"><input type="radio" name="reason" value="correction" x-model="adjust.reason" class="peer sr-only"><span class="flex items-center justify-center h-11 px-2 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary">Correction</span></label>
    </div></fieldset>
    <fieldset x-show="isGain()" x-cloak><legend class="text-base font-medium text-ink mb-2">Why is stock higher?</legend>
    <div class="grid grid-cols-2 gap-px rounded-lg border border-line overflow-hidden bg-line">
      <label class="relative"><input type="radio" name="reason" value="found" x-model="adjust.reason" class="peer sr-only"><span class="flex items-center justify-center h-11 px-2 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary">Found</span></label>
      <label class="relative"><input type="radio" name="reason" value="correction" x-model="adjust.reason" class="peer sr-only"><span class="flex items-center justify-center h-11 px-2 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary">Correction</span></label>
    </div></fieldset>
    <div x-show="askSerials()" x-cloak>
      <?= bz_field('Serial numbers (optional)', bz_textarea('serials', '', ['id' => 'adj_sn', 'rows' => 3, 'placeholder' => 'One per line']), ['for' => 'adj_sn', 'hint' => 'Which units left or came back.']) ?>
    </div>
    <?= bz_field('Note (optional)', bz_input('note', ['id' => 'adj_note', 'maxlength' => 500, 'placeholder' => 'For example: dropped in delivery']), ['for' => 'adj_note']) ?>
  </form>
<?= bz_sheet_close(bz_button('Save adjustment', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="stock-adjust-f" :disabled="cannotSave()"'])) ?>

</div>

<script nonce="<?= csp_nonce() ?>">
(function () {
  // Phone row sheet copies the menu; route the copy to the real button.
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-adjust]');
    var root = document.querySelector('[x-data="inventoryAdjust"]');
    if (!b || !root || !window.bizlqSheet) return;
    if (!root.contains(b)) {
      e.stopPropagation();
      window.bizlqSheet.close('bz-row-sheet');
      var real = root.querySelector('[data-adjust="' + b.getAttribute('data-adjust') + '"]');
      if (real) real.click();
      return;
    }
    window.bizlqSheet.open('stock-adjust', b);
  }, true);
})();
</script>
