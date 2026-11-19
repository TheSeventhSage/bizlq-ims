<?php
// Locations list, Main first, with stock held.
/** @var Bizlq\Core\Kernel\View $v */
$hidden = '<input type="hidden" name="csrf_token" value="' . e($csrf) . '">';
$add = bz_button('Add a location', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('loc-add'), 'class' => 'flex-1 sm:flex-none']);
$qty = fn($q) => rtrim(rtrim(number_format((float)$q, 4, '.', ','), '0'), '.');
?>
<?= bz_page('Locations', ['subtitle' => 'Shops and stores that hold stock. Main holds whatever is not elsewhere.']) ?>
<?php if ($error): ?>
<p class="mb-4 max-w-3xl rounded-lg bg-danger-bg px-4 py-3 text-base text-danger-fg" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden max-w-3xl']) ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . count($locations) . (count($locations) === 1 ? ' location' : ' locations') . '</p>', $add) ?>
  <?= bz_table_open(['Name', 'Address', ['Stock held', 'right'], 'Status', '']) ?>
    <?php foreach ($locations as $l): $main = (int)$l['is_main'] === 1; $id = (int)$l['id']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($l['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($l['address'] ?? '') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= $main ? '<span class="font-normal text-ink-3">the rest</span>' : e($qty($l['held'])) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $main ? bz_badge('Main', 'info') : ((int)$l['is_active'] ? bz_badge('In use', 'success') : bz_badge('Off')) ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_button('Edit', bz_sheet_trigger('loc-edit-' . $id)),
          $main ? '' : bz_menu_post('Delete', $url . '/' . $id . '/delete', [], ['confirm' => 'Delete the location ' . $l['name'] . '?', 'danger' => true]),
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
<?= bz_card_close() ?>

<?= bz_sheet_open('loc-add', 'Add a location') ?>
  <form method="post" action="<?= e($url) ?>" id="loc-add-f" class="space-y-4">
    <?= $hidden ?>
    <?= bz_field('Name', bz_input('name', ['id' => 'l_name', 'maxlength' => 120, 'required' => true, 'value' => $old['name'] ?? '', 'placeholder' => 'Ikeja branch']), ['for' => 'l_name']) ?>
    <?= bz_field('Address', bz_input('address', ['id' => 'l_addr', 'maxlength' => 255, 'value' => $old['address'] ?? '']), ['for' => 'l_addr']) ?>
  </form>
<?= bz_sheet_close(bz_button('Add a location', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="loc-add-f"'])) ?>
<?php foreach ($locations as $l): $main = (int)$l['is_main'] === 1; $id = (int)$l['id']; ?>
<?= bz_sheet_open('loc-edit-' . $id, 'Edit location') ?>
  <form method="post" action="<?= e($url . '/' . $id) ?>" id="loc-edit-f-<?= $id ?>" class="space-y-4">
    <?= $hidden ?>
    <?= bz_field('Name', bz_input('name', ['id' => 'l_name_' . $id, 'maxlength' => 120, 'required' => true, 'value' => $l['name']]), ['for' => 'l_name_' . $id]) ?>
    <?= bz_field('Address', bz_input('address', ['id' => 'l_addr_' . $id, 'maxlength' => 255, 'value' => $l['address'] ?? '']), ['for' => 'l_addr_' . $id]) ?>
    <?php if ($main): ?><input type="hidden" name="is_active" value="1"><?php else: ?>
    <?= bz_toggle('is_active', 'In use', ['checked' => (bool)(int)$l['is_active'], 'hint' => 'Turn off to stop using this location.']) ?>
    <?php endif; ?>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="loc-edit-f-' . $id . '"'])) ?>
<?php endforeach; ?>
