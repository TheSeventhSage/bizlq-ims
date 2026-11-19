<?php
// Team members: add, change role, set locations, switch off, remove.
$self = BASE_URL . '/users.php';
$heads = array_merge(['User', 'Email', 'Role'], $showLocs ? ['Works at'] : [], ['Status', 'Last login', '']);
$add = bz_button('Add user', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('user-add'), 'class' => 'flex-1 sm:flex-none']);
$count = count($users);
$assignedOf = [];
if ($showLocs) foreach ($users as $u) $assignedOf[(int)$u['id']] = $u['is_owner'] ? [] : UserModel::locationIds((int)$u['id']);
?>
<?= bz_page('Users', ['subtitle' => 'Invite teammates and assign what they can do.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . $count . ($count === 1 ? ' user' : ' users') . '</p>', $add) ?>
  <?= bz_table_open($heads) ?>
    <?php foreach ($users as $u): $uid = (int)$u['id']; $owner = (bool)$u['is_owner']; $assigned = $assignedOf[$uid] ?? []; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($u['username']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($u['email'] ?? '') ?></td>
      <td class="<?= bz_td_class('', 'value') ?>">
        <?php if ($owner): ?>
        <?= bz_badge('Owner', 'info') ?>
        <?php else: ?>
        <form method="POST" action="<?= e($self) ?>">
          <?= CSRF::field() ?><input type="hidden" name="action" value="set_role"><input type="hidden" name="user_id" value="<?= $uid ?>">
          <?= bz_select('role_id', array_column($assignable, 'name', 'id'), (int)$u['role_id'], ['aria-label' => 'Role for ' . $u['username'], 'data-autosubmit' => true, 'class' => 'w-36 sm:w-44']) ?>
        </form>
        <?php endif; ?>
      </td>
      <?php if ($showLocs): ?>
      <td class="<?= bz_td_class('muted') ?>"><?= $owner || !$assigned ? 'All locations' : e(implode(', ', array_map(fn($id) => $locName[$id] ?? '?', $assigned))) ?></td>
      <?php endif; ?>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $u['is_active'] ? bz_badge('Active', 'success') : bz_badge('Inactive') ?></td>
      <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= $u['last_login_at'] ? e(date('j M Y', strtotime($u['last_login_at']))) : 'Never' ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>">
        <?php if ($owner): ?>
        <span class="text-sm text-ink-3">Protected</span>
        <?php else: ?>
        <?= bz_menu([
            $showLocs ? bz_menu_button('Set locations', bz_sheet_trigger('user-locs-' . $uid)) : '',
            bz_menu_post($u['is_active'] ? 'Deactivate' : 'Activate', $self, ['action' => 'toggle_active', 'user_id' => $uid, 'active' => $u['is_active'] ? '0' : '1']),
            bz_menu_post('Delete', $self, ['action' => 'delete', 'user_id' => $uid], ['confirm' => 'Remove ' . $u['username'] . '?', 'danger' => true]),
        ]) ?>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
<?= bz_card_close() ?>

<?= bz_sheet_open('user-add', 'Add a user') ?>
  <form method="POST" action="<?= e($self) ?>" id="user-add-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="add">
    <?= bz_field('Username', bz_input('username', ['id' => 'u_name', 'required' => true, 'maxlength' => 100, 'autocomplete' => 'off']), ['for' => 'u_name']) ?>
    <?= bz_field('Email', bz_input('email', ['id' => 'u_email', 'type' => 'email', 'required' => true, 'maxlength' => 200, 'autocomplete' => 'off']), ['for' => 'u_email']) ?>
    <?= bz_field('Password', bz_input('password', ['id' => 'u_pass', 'type' => 'password', 'required' => true, 'minlength' => 8, 'autocomplete' => 'new-password']), ['for' => 'u_pass', 'hint' => 'At least 8 characters.']) ?>
    <?= bz_field('Role', bz_select('role_id', array_column($assignable, 'name', 'id'), null, ['id' => 'u_role', 'required' => true]), ['for' => 'u_role']) ?>
  </form>
<?= bz_sheet_close(bz_button('Create user', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="user-add-f"'])) ?>

<?php if ($showLocs): foreach ($users as $u): if ($u['is_owner']) continue; $uid = (int)$u['id']; $assigned = $assignedOf[$uid] ?? []; ?>
<?= bz_sheet_open('user-locs-' . $uid, 'Where ' . $u['username'] . ' works') ?>
  <form method="POST" action="<?= e($self) ?>" id="user-locs-f-<?= $uid ?>" class="space-y-1">
    <?= CSRF::field() ?><input type="hidden" name="action" value="set_locations"><input type="hidden" name="user_id" value="<?= $uid ?>">
    <?php foreach ($userLocs as $l): ?>
    <?= bz_check('location_ids[]', $l['name'], ['value' => (int)$l['id'], 'checked' => in_array((int)$l['id'], $assigned, true)]) ?>
    <?php endforeach; ?>
    <p class="pt-2 text-sm text-ink-3">Tick none for every location.</p>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="user-locs-f-' . $uid . '"'])) ?>
<?php endforeach; endif; ?>
