<?php
// Product form; cost and price fields follow the user's abilities.
/** @var Bizlq\Core\Kernel\View $v */
$in = 'w-full rounded-lg border border-line bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
$val = fn(string $k, $default = '') => $v->e(array_key_exists($k, $old) ? $old[$k] : ($p[$k] ?? $default));
$naira = fn(string $k) => array_key_exists($k, $old) ? $v->e($old[$k]) : (isset($p[$k]) ? number_format($p[$k] / 100, 2, '.', '') : '');
$err = fn(string $k) => isset($errors[$k]) ? '<p class="mt-1 text-xs text-danger">' . $v->e($errors[$k]) . '</p>' : '';
$action = $p ? $url . '/' . (int)$p['id'] : $url;
?>
<?= ui_page_header($p ? 'Edit ' . $p['name'] : 'Add a product', ['actions' => ui_btn('Back to products', ['href' => $url, 'variant' => 'ghost'])]) ?>
<?php if ($errors): ?>
  <div class="mb-6 rounded-xl border border-danger/30 bg-danger-bg px-4 py-3 text-sm text-danger" role="alert">Nothing was saved. Please fix the fields marked below.</div>
<?php endif; ?>
<form method="post" action="<?= $v->e($action) ?>" enctype="multipart/form-data" class="max-w-3xl space-y-6">
  <input type="hidden" name="csrf_token" value="<?= $v->e($csrf) ?>">
  <?= ui_panel_open(['title' => 'Product']) ?>
    <div class="grid gap-4 sm:grid-cols-2">
      <div class="sm:col-span-2"><?= ui_field('<input id="f_name" name="name" maxlength="200" required value="' . $val('name') . '" class="' . $in . '">' . $err('name'), ['label' => 'Name', 'for' => 'f_name', 'required' => true]) ?></div>
      <?php $copts = '<option value="">Choose a category</option>'; $cur = (int)($old['category_id'] ?? $p['category_id'] ?? 0); foreach ($categories as $c) $copts .= '<option value="' . (int)$c['id'] . '"' . ($cur === (int)$c['id'] ? ' selected' : '') . '>' . $v->e($c['name']) . '</option>'; ?>
      <div data-cat-quick="<?= $v->e($categoryUrl ?? '') ?>" data-csrf="<?= $v->e($csrf) ?>">
        <?= ui_field('<div class="flex gap-2"><select id="f_cat" name="category_id" required class="' . $in . '">' . $copts . '</select>'
            . (($canCategory ?? false) ? '<button type="button" data-cat-open class="shrink-0 h-[42px] px-3 rounded-lg border border-line bg-surface text-sm font-semibold text-ink hover:bg-surface-2">New</button>' : '')
            . '</div>' . $err('category_id'), ['label' => 'Category', 'for' => 'f_cat', 'required' => true]) ?>
        <?php if ($canCategory ?? false): ?>
        <div data-cat-modal hidden class="ims-dlg-back">
          <div class="ims-dlg" role="dialog" aria-modal="true" aria-labelledby="cat-modal-t">
            <h2 class="ims-dlg-title" id="cat-modal-t">New category</h2>
            <label for="cat-modal-name" class="block mt-4 text-sm font-medium text-ink-2 mb-1">Name</label>
            <input id="cat-modal-name" type="text" maxlength="100" autocomplete="off" class="<?= $in ?>">
            <p data-cat-error class="mt-2 text-sm text-danger" role="alert" hidden></p>
            <div class="ims-dlg-actions">
              <button type="button" data-cat-cancel class="ims-dlg-btn">Cancel</button>
              <button type="button" data-cat-add class="ims-dlg-btn is-primary">Add category</button>
            </div>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <div><?= ui_field('<input id="f_unit" name="unit" maxlength="50" required value="' . $val('unit', 'pieces') . '" class="' . $in . '">' . $err('unit'), ['label' => 'Unit', 'for' => 'f_unit', 'hint' => 'For example pieces, kg, carton.']) ?></div>
      <div><?= ui_field('<input id="f_price" name="selling_price" inputmode="decimal" required value="' . $naira('selling_price') . '" class="' . $in . '"' . ($canPrice ? '' : ' readonly') . '>' . $err('selling_price'), ['label' => 'Selling price (₦)', 'for' => 'f_price', 'required' => true, 'hint' => $canPrice ? '' : 'You may not change prices.']) ?></div>
      <?php if ($money || !$p): ?>
      <div><?= ui_field('<input id="f_cost" name="cost_price" inputmode="decimal" required value="' . $naira('cost_price') . '" class="' . $in . '">' . $err('cost_price'), ['label' => 'Cost price (₦)', 'for' => 'f_cost', 'required' => true, 'hint' => 'What one unit costs you.']) ?></div>
      <?php endif; ?>
      <div><?= ui_field('<input id="f_reorder" name="reorder_level" inputmode="numeric" value="' . $val('reorder_level', '0') . '" class="' . $in . '">' . $err('reorder_level'), ['label' => 'Reorder level', 'for' => 'f_reorder', 'hint' => 'Warn when stock falls to this.']) ?></div>
      <?php if (!$p): ?>
      <div><?= ui_field('<input id="f_open" name="initial_quantity" inputmode="decimal" value="' . $val('initial_quantity', '0') . '" class="' . $in . '">' . $err('initial_quantity'), ['label' => 'Opening stock', 'for' => 'f_open', 'hint' => 'Recorded in the stock ledger.']) ?></div>
      <?php endif; ?>
      <?php if ($taxes): ?>
        <?php $topts = '<option value="0">Use the category class</option>'; $ct = (int)($old['tax_class_id'] ?? $p['tax_class_id'] ?? 0); foreach ($taxes as $t) $topts .= '<option value="' . (int)$t['id'] . '"' . ($ct === (int)$t['id'] ? ' selected' : '') . '>' . $v->e($t['name']) . ' (' . $v->e((string)$t['rate']) . '%)</option>'; ?>
        <div><?= ui_field('<select id="f_tax" name="tax_class_id" class="' . $in . '">' . $topts . '</select>' . $err('tax_class_id'), ['label' => 'Tax class', 'for' => 'f_tax']) ?></div>
      <?php endif; ?>
      <div class="sm:col-span-2"><?= ui_field('<textarea id="f_desc" name="description" rows="3" maxlength="2000" class="' . $in . '">' . $val('description') . '</textarea>' . $err('description'), ['label' => 'Description', 'for' => 'f_desc']) ?></div>
      <?php if (!empty($p['image_path'])): ?><div class="sm:col-span-2"><img src="<?= $v->e(\Ims\Kernel\Urls::to($p['image_path'])) ?>" alt="Current photo" class="w-24 h-24 rounded-lg object-cover border border-line"></div><?php endif; ?>
      <div class="sm:col-span-2"><?= ui_field('<input id="f_img" type="file" name="image" accept="image/jpeg,image/png,image/webp" class="text-sm text-ink-2">' . $err('image'), ['label' => 'Photo', 'for' => 'f_img', 'hint' => 'JPG, PNG or WebP, up to 2 MB.']) ?></div>
    </div>
  <?= ui_panel_close() ?>
  <?php if ($p && $money): ?>
    <p class="text-sm text-ink-2">Margin <?= $p['margin_pct'] === null ? '-' : $v->e(number_format($p['margin_pct'], 1)) . '%' ?> of the selling price<?= $p['markup_pct'] === null ? '' : ' (markup ' . $v->e(number_format($p['markup_pct'], 1)) . '% on cost)' ?>.</p>
  <?php endif; ?>
  <div class="flex gap-3"><?= ui_btn($p ? 'Save changes' : 'Add product', ['type' => 'submit']) ?></div>
</form>
