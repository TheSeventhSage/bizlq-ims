<?php
// Roles: built-in ones are read only; custom roles are edited in sheets.
// Permission groups for the role editor; each group folds open.
if (!function_exists('renderPermCheckboxes')) {
    function renderPermCheckboxes(array $catalogue, array $selected): void
    {
        echo '<div class="divide-y divide-line border-y border-line">';
        foreach ($catalogue as $group => $perms) {
            $boxes = '';
            $on = 0;
            foreach ($perms as $p) {
                $has = in_array($p['key'], $selected, true);
                $on += $has ? 1 : 0;
                $boxes .= bz_check('perms[]', $p['label'], ['value' => $p['key'], 'checked' => $has]);
            }
            echo bz_disclosure($group . ' (' . $on . ' of ' . count($perms) . ')', '<div class="space-y-1">' . $boxes . '</div>');
        }
        echo '</div>';
    }
}
$self = BASE_URL . '/roles.php';
$add = bz_button('New role', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('role-new'), 'class' => 'flex-1 sm:flex-none']);
$count = count($roles);
$nameField = fn(string $id, string $val) => bz_field('Role name', bz_input('name', ['id' => 'r_name_' . $id, 'required' => true, 'maxlength' => 60, 'value' => $val, 'placeholder' => 'Stock clerk']), ['for' => 'r_name_' . $id]);
$descField = fn(string $id, string $val) => bz_field('Description', bz_input('description', ['id' => 'r_desc_' . $id, 'maxlength' => 200, 'value' => $val]), ['for' => 'r_desc_' . $id]);
?>
<?= bz_page('Roles', ['subtitle' => 'Control exactly what each role can do. Built-in roles are ready to use.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . $count . ($count === 1 ? ' role' : ' roles') . '</p>', $add) ?>
  <?= bz_table_open(['Role', 'Description', ['Users', 'right'], 'Permissions', 'Type', '']) ?>
    <?php foreach ($roles as $r): $isSys = (int)$r['is_system'] === 1; $rid = (int)$r['id']; $owner = $r['name'] === 'Owner'; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($r['name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($r['description'] ?? '') ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= (int)$r['user_count'] ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= $owner ? 'All permissions' : (int)$r['permission_count'] . ((int)$r['permission_count'] === 1 ? ' permission' : ' permissions') ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $isSys ? bz_badge('Built-in', 'info') : bz_badge('Custom') ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          $isSys ? bz_menu_button('View permissions', bz_sheet_trigger('role-view-' . $rid)) : bz_menu_button('Edit', bz_sheet_trigger('role-edit-' . $rid)),
          $isSys ? '' : bz_menu_post('Delete', $self, ['action' => 'delete', 'role_id' => $rid], ['confirm' => 'Delete this role?', 'danger' => true]),
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
<?= bz_card_close() ?>

<?= bz_sheet_open('role-new', 'New role') ?>
  <form method="POST" action="<?= e($self) ?>" id="role-new-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="create">
    <?= $nameField('new', '') ?>
    <?= $descField('new', '') ?>
    <?php renderPermCheckboxes($catalogue, []); ?>
  </form>
<?= bz_sheet_close(bz_button('Create role', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="role-new-f"'])) ?>

<?php foreach ($roles as $r): $isSys = (int)$r['is_system'] === 1; $rid = (int)$r['id']; $keys = $roleKeys[$rid]; ?>
<?php if ($isSys): ?>
<?= bz_sheet_open('role-view-' . $rid, $r['name']) ?>
  <p class="text-base text-ink-2">Built-in roles cannot be edited.</p>
  <?php if ($r['name'] === 'Owner'): ?>
  <p class="mt-3 text-base font-semibold text-ink">Everything</p>
  <?php else: ?>
  <ul class="mt-3 flex flex-wrap gap-2">
    <?php foreach ($keys as $k): ?><li><?= bz_badge($k) ?></li><?php endforeach; ?>
  </ul>
  <?php endif; ?>
<?= bz_sheet_close() ?>
<?php else: ?>
<?= bz_sheet_open('role-edit-' . $rid, 'Edit role') ?>
  <form method="POST" action="<?= e($self) ?>" id="role-edit-f-<?= $rid ?>" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="role_id" value="<?= $rid ?>">
    <?= $nameField((string)$rid, $r['name']) ?>
    <?= $descField((string)$rid, $r['description'] ?? '') ?>
    <?php renderPermCheckboxes($catalogue, $keys); ?>
  </form>
<?= bz_sheet_close(bz_button('Save changes', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="role-edit-f-' . $rid . '"'])) ?>
<?php endif; ?>
<?php endforeach; ?>
