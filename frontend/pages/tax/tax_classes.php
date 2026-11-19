<?php
// Tax classes: kinds, rates, default, and which category uses which.
/** @var Bizlq\Core\Kernel\View $v */
$hidden = '<input type="hidden" name="csrf_token" value="' . e($csrf) . '">';
$add = bz_button('Add a tax class', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('tax-add'), 'class' => 'flex-1 sm:flex-none']);
$kindTone = ['standard' => 'info', 'zero_rated' => 'success', 'exempt' => 'neutral'];
$classOpts = [0 => 'No tax'] + array_column($classes, 'name', 'id');
?>
<?= bz_page('Tax classes', ['subtitle' => "Rates applied to your sales. A product uses its category's class unless it has its own."]) ?>
<?php if ($error): ?>
<p class="mb-4 max-w-3xl rounded-lg bg-danger-bg px-4 py-3 text-base text-danger-fg" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<div class="space-y-6 max-w-3xl">
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . count($classes) . (count($classes) === 1 ? ' class' : ' classes') . '</p>', $add) ?>
  <?php if (!$classes): ?>
  <?= bz_empty('Nothing is taxed until you add a class, for example Standard VAT at 7.5%.', $add) ?>
  <?php else: ?>
  <?= bz_table_open(['Name', 'Kind', ['Rate', 'right'], 'Used by', 'Status', '']) ?>
    <?php foreach ($classes as $c): $id = (int)$c['id']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($c['name']) ?></td>
      <td class="<?= bz_td_class('', 'sub') ?>"><?= bz_badge(ucfirst(str_replace('_', '-', $c['kind'])), $kindTone[$c['kind']] ?? 'neutral') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= e(number_format((float)$c['rate'], 2)) ?>%</td>
      <td class="<?= bz_td_class('muted') ?> text-sm"><?= (int)$c['products'] ?> product(s), <?= (int)$c['categories'] ?> category(ies)</td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $c['is_default'] ? bz_badge('Default', 'info') : '' ?><?= $c['is_active'] ? '' : ' ' . bz_badge('Off') ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_button('Edit', bz_sheet_trigger('tax-edit-' . $id)),
          bz_menu_post('Delete', $url . '/' . $id . '/delete', [], ['confirm' => 'Delete the tax class ' . $c['name'] . '?', 'danger' => true]),
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if ($categories && $classes): ?>
<?= bz_card_open(['title' => 'Categories', 'note' => "Each category's products use this class unless a product has its own.", 'pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_table_open(['Category', 'Tax class']) ?>
    <?php foreach ($categories as $cat): ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($cat['name']) ?></td>
      <td class="<?= bz_td_class('', 'value') ?>">
        <form method="post" action="<?= e($url . '/categories') ?>" class="flex gap-2">
          <?= $hidden ?><input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
          <?= bz_select('tax_class_id', $classOpts, (int)$cat['tax_class_id'], ['aria-label' => 'Tax class for ' . $cat['name'], 'data-autosubmit' => true, 'class' => 'w-40 sm:w-56']) ?>
          <noscript><?= bz_button('Set', ['type' => 'submit', 'variant' => 'secondary']) ?></noscript>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
<?= bz_card_close() ?>
<?php endif; ?>
</div>

<?= bz_sheet_open('tax-add', 'Add a tax class') ?>
  <form method="post" action="<?= e($url) ?>" id="tax-add-f" class="space-y-4">
    <?= $hidden ?>
    <?= bz_field('Name', bz_input('name', ['id' => 't_name', 'maxlength' => 120, 'required' => true, 'value' => $old['name'] ?? '', 'placeholder' => 'Standard VAT']), ['for' => 't_name']) ?>
    <?= bz_field('Kind', bz_select('kind', $kinds, $old['kind'] ?? 'standard', ['id' => 't_kind']), ['for' => 't_kind', 'hint' => 'Zero-rated and exempt classes always charge 0%.']) ?>
    <?= bz_field('Rate (%)', bz_input('rate', ['id' => 't_rate', 'inputmode' => 'decimal', 'value' => $old['rate'] ?? '7.5']), ['for' => 't_rate']) ?>
    <?= bz_toggle('is_default', 'Make this the default class') ?>
  </form>
<?= bz_sheet_close(bz_button('Add a tax class', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="tax-add-f"'])) ?>
<?php foreach ($classes as $c): $id = (int)$c['id']; ?>
<?= bz_sheet_open('tax-edit-' . $id, 'Edit tax class') ?>
  <form method="post" action="<?= e($url . '/' . $id) ?>" id="tax-edit-f-<?= $id ?>" class="space-y-4">
    <?= $hidden ?>
    <?= bz_field('Name', bz_input('name', ['id' => 't_name_' . $id, 'maxlength' => 120, 'required' => true, 'value' => $c['name']]), ['for' => 't_name_' . $id]) ?>
    <?= bz_field('Kind', bz_select('kind', $kinds, $c['kind'], ['id' => 't_kind_' . $id]), ['for' => 't_kind_' . $id]) ?>
    <?= bz_field('Rate (%)', bz_input('rate', ['id' => 't_rate_' . $id, 'inputmode' => 'decimal', 'value' => (string)$c['rate']]), ['for' => 't_rate_' . $id]) ?>
    <?= bz_toggle('is_default', 'Default', ['checked' => (bool)$c['is_default']]) ?>
    <?= bz_toggle('is_active', 'In use', ['checked' => (bool)$c['is_active']]) ?>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="tax-edit-f-' . $id . '"'])) ?>
<?php endforeach; ?>
