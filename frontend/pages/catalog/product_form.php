<?php
// Product form; cost and price fields follow the user's abilities.
/** @var Bizlq\Core\Kernel\View $v */
$val   = fn(string $k, $default = '') => (string)(array_key_exists($k, $old) ? $old[$k] : ($p[$k] ?? $default));
$naira = fn(string $k) => array_key_exists($k, $old) ? (string)$old[$k] : (isset($p[$k]) ? number_format($p[$k] / 100, 2, '.', '') : '');
$err   = fn(string $k) => $errors[$k] ?? '';
$action = $p ? $url . '/' . (int)$p['id'] : $url;
$curCat = (int)($old['category_id'] ?? $p['category_id'] ?? 0);
$curTax = (int)($old['tax_class_id'] ?? $p['tax_class_id'] ?? 0);
$taxOpts = [0 => 'Use the category class'];
foreach ($taxes as $t) $taxOpts[(int)$t['id']] = $t['name'] . ' (' . (string)$t['rate'] . '%)';
?>
<?= bz_page($p ? 'Edit product' : 'Add product', ['subtitle' => $p ? $p['name'] : '', 'back' => [$url, 'Products']]) ?>
<form method="post" action="<?= e($action) ?>" enctype="multipart/form-data" class="max-w-2xl">
  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
  <?= bz_card_open() ?>
    <?php if ($errors): ?>
    <p class="mb-4 rounded-lg bg-danger-bg px-4 py-3 text-base text-danger-fg" role="alert">Nothing was saved. Please fix the fields marked below.</p>
    <?php endif; ?>
    <div class="space-y-4">
      <?= bz_field('Name', bz_input('name', ['id' => 'f_name', 'maxlength' => 200, 'required' => true, 'value' => $val('name')]), ['for' => 'f_name', 'error' => $err('name')]) ?>
      <div data-cat-quick="<?= e($categoryUrl ?? '') ?>" data-csrf="<?= e($csrf) ?>">
        <?= bz_field('Category', '<div class="flex gap-2">'
            . bz_select('category_id', ['' => 'Choose a category'] + array_column($categories, 'name', 'id'), $curCat ?: '', ['id' => 'f_cat', 'required' => true])
            . (($canCategory ?? false) ? bz_button('New', ['variant' => 'secondary', 'attrs' => 'data-cat-open', 'class' => 'shrink-0']) : '')
            . '</div>', ['for' => 'f_cat', 'error' => $err('category_id')]) ?>
        <?php if ($canCategory ?? false): ?>
        <div data-cat-modal hidden class="ims-dlg-back">
          <div class="ims-dlg" role="dialog" aria-modal="true" aria-labelledby="cat-modal-t">
            <h2 class="ims-dlg-title" id="cat-modal-t">New category</h2>
            <label for="cat-modal-name" class="block mt-4 mb-1 text-sm font-medium text-ink-2">Name</label>
            <input id="cat-modal-name" type="text" maxlength="100" autocomplete="off" class="<?= bz_input_class() ?>">
            <p data-cat-error class="mt-2 text-sm text-danger-fg" role="alert" hidden></p>
            <div class="ims-dlg-actions">
              <button type="button" data-cat-cancel class="ims-dlg-btn">Cancel</button>
              <button type="button" data-cat-add class="ims-dlg-btn is-primary">Add category</button>
            </div>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <div class="grid sm:grid-cols-2 gap-4">
        <?= bz_field('Selling price (₦)', bz_input('selling_price', ['id' => 'f_price', 'inputmode' => 'decimal', 'required' => true, 'value' => $naira('selling_price'), 'readonly' => !$canPrice]),
            ['for' => 'f_price', 'error' => $err('selling_price'), 'hint' => $canPrice ? '' : 'You may not change prices.']) ?>
        <?php if ($money || !$p): ?>
        <?= bz_field('Cost price (₦)', bz_input('cost_price', ['id' => 'f_cost', 'inputmode' => 'decimal', 'required' => true, 'value' => $naira('cost_price')]),
            ['for' => 'f_cost', 'error' => $err('cost_price'), 'hint' => 'What one unit costs you.']) ?>
        <?php endif; ?>
        <?= bz_field('Unit', bz_input('unit', ['id' => 'f_unit', 'maxlength' => 50, 'required' => true, 'value' => $val('unit', 'pieces')]),
            ['for' => 'f_unit', 'error' => $err('unit'), 'hint' => 'For example pieces, kg, carton.']) ?>
        <?php if (!$p): ?>
        <?= bz_field('Opening stock', bz_input('initial_quantity', ['id' => 'f_open', 'inputmode' => 'decimal', 'value' => $val('initial_quantity', '0')]),
            ['for' => 'f_open', 'error' => $err('initial_quantity'), 'hint' => 'How many you have now.']) ?>
        <?php endif; ?>
      </div>
      <?php if ($p && $money): ?>
      <p class="text-sm text-ink-3">Margin <?= $p['margin_pct'] === null ? '-' : e(number_format($p['margin_pct'], 1)) . '%' ?> of the selling price<?= $p['markup_pct'] === null ? '' : ' (markup ' . e(number_format($p['markup_pct'], 1)) . '% on cost)' ?>.</p>
      <?php endif; ?>
      <?php ob_start(); ?>
        <?= bz_toggle('track_serials', 'Track serial numbers', ['off' => '0', 'checked' => (bool)(int)$val('track_serials', '0'), 'hint' => 'One serial per unit, at stock-in and at the till.']) ?>
        <?= bz_field('Reorder level', bz_input('reorder_level', ['id' => 'f_reorder', 'inputmode' => 'numeric', 'value' => $val('reorder_level', '0')]),
            ['for' => 'f_reorder', 'error' => $err('reorder_level'), 'hint' => 'Warn when stock falls to this.']) ?>
        <?php if ($taxes): ?>
        <?= bz_field('Tax class', bz_select('tax_class_id', $taxOpts, $curTax, ['id' => 'f_tax']), ['for' => 'f_tax', 'error' => $err('tax_class_id')]) ?>
        <?php endif; ?>
        <?= bz_field('Description', bz_textarea('description', $val('description'), ['id' => 'f_desc', 'maxlength' => 2000]), ['for' => 'f_desc', 'error' => $err('description')]) ?>
        <?php if (!empty($p['image_path'])): ?><img src="<?= e(\Ims\Kernel\Urls::to($p['image_path'])) ?>" alt="Current photo" class="w-24 h-24 rounded-lg object-cover border border-line"><?php endif; ?>
        <?= bz_field('Photo', '<input id="f_img" type="file" name="image" accept="image/jpeg,image/png,image/webp" class="block w-full text-base text-ink-2 file:mr-3 file:h-11 file:px-4 file:rounded-lg file:border file:border-solid file:border-line file:bg-surface file:font-semibold file:text-ink">',
            ['for' => 'f_img', 'error' => $err('image'), 'hint' => 'JPG, PNG or WebP, up to 2 MB.']) ?>
      <?php $more = ob_get_clean(); ?>
      <?= bz_disclosure('More options', $more, (bool)array_intersect(array_keys($errors), ['reorder_level', 'tax_class_id', 'description', 'image'])) ?>
    </div>
    <div class="mt-6 flex flex-col-reverse sm:flex-row sm:justify-end gap-3">
      <?= bz_button('Cancel', ['href' => $url, 'variant' => 'secondary']) ?>
      <?= bz_button($p ? 'Save changes' : 'Add product', ['type' => 'submit', 'size' => 'lg']) ?>
    </div>
  <?= bz_card_close() ?>
</form>
