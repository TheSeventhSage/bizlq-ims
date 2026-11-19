<?php
// Supplier list with add and edit sheets.
$add = bz_button('Add supplier', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('sup-add'), 'class' => 'flex-1 sm:flex-none']);
$count = '<p class="flex-1 text-base text-ink-2">' . count($suppliers) . (count($suppliers) === 1 ? ' supplier' : ' suppliers') . '</p>';
$supFields = function (array $s, string $suffix): string {
    $v = fn(string $k) => (string)($s[$k] ?? '');
    return bz_field('Name', bz_input('name', ['id' => 's_name' . $suffix, 'required' => true, 'maxlength' => 160, 'value' => $v('name')]), ['for' => 's_name' . $suffix])
        . bz_field('Contact', bz_input('contact_name', ['id' => 's_contact' . $suffix, 'maxlength' => 120, 'value' => $v('contact_name')]), ['for' => 's_contact' . $suffix])
        . '<div class="grid gap-4 sm:grid-cols-2">'
        . bz_field('Email', bz_input('email', ['id' => 's_email' . $suffix, 'type' => 'email', 'maxlength' => 200, 'value' => $v('email')]), ['for' => 's_email' . $suffix])
        . bz_field('Phone', bz_input('phone', ['id' => 's_phone' . $suffix, 'maxlength' => 60, 'value' => $v('phone')]), ['for' => 's_phone' . $suffix])
        . '</div>'
        . bz_field('Terms', bz_input('terms', ['id' => 's_terms' . $suffix, 'maxlength' => 200, 'value' => $v('terms'), 'placeholder' => 'e.g. Net 30']), ['for' => 's_terms' . $suffix]);
};
?>
<?= bz_page('Suppliers', ['subtitle' => 'Who you buy stock from.']) ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($count, $add) ?>
  <?php if (!$suppliers): ?>
  <?= bz_empty('No suppliers yet.', bz_button('Add your first supplier', ['attrs' => bz_sheet_trigger('sup-add')])) ?>
  <?php else: ?>
  <?= bz_table_open(['Supplier', 'Contact', 'Terms', ['POs', 'right'], 'Status', '']) ?>
    <?php foreach ($suppliers as $s): $id = (int)$s['id']; $deletable = (int)$s['po_count'] === 0 && (int)$s['is_system'] === 0; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?> [overflow-wrap:anywhere]"><?= e($s['name']) ?><?php if (!empty($s['email'])): ?><span class="block text-sm font-normal text-ink-2"><?= e($s['email']) ?></span><?php endif; ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($s['contact_name'] ?? '-') ?><?php if (!empty($s['phone'])): ?><span class="block text-sm text-ink-3"><?= e($s['phone']) ?></span><?php endif; ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($s['terms'] ?? '-') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= (int)$s['po_count'] ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= (int)$s['is_active'] ? bz_badge('Active', 'success') : bz_badge('Inactive') ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_button('Edit', bz_sheet_trigger('sup-edit-' . $id)),
          $deletable ? bz_menu_post('Delete', BASE_URL . '/suppliers.php', ['action' => 'delete', 'id' => $id], ['confirm' => 'Delete ' . $s['name'] . '?', 'danger' => true]) : '',
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?= bz_sheet_open('sup-add', 'Add supplier') ?>
  <form method="POST" id="sup-add-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="create">
    <?= $supFields([], '') ?>
  </form>
<?= bz_sheet_close(bz_button('Create supplier', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="sup-add-f"'])) ?>

<?php foreach ($suppliers as $s): $id = (int)$s['id']; ?>
<?= bz_sheet_open('sup-edit-' . $id, 'Edit supplier') ?>
  <form method="POST" id="sup-edit-f-<?= $id ?>" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $id ?>">
    <?= $supFields($s, '_' . $id) ?>
    <?= bz_toggle('is_active', 'Active', ['checked' => (bool)(int)$s['is_active'], 'hint' => 'Turn off to stop buying from this supplier.']) ?>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="sup-edit-f-' . $id . '"'])) ?>
<?php endforeach; ?>
