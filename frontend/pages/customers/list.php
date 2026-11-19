<?php
// Customers list with add and edit sheets.
$url = BASE_URL . '/customers.php';
$add = bz_button('Add customer', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('cust-add'), 'class' => 'flex-1 sm:flex-none']);
$inv = bz_button('Invoices & receivables', ['href' => BASE_URL . '/invoices.php', 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']);
$count = '<p class="flex-1 text-base text-ink-2">' . count($customers) . (count($customers) === 1 ? ' customer' : ' customers') . '</p>';
?>
<?= bz_page('Customers', ['subtitle' => 'Who you sell to, and who owes you.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($count, $inv . $add) ?>
  <?php if (!$customers): ?>
  <?= bz_empty('No customers yet.', bz_button('Add your first customer', ['attrs' => bz_sheet_trigger('cust-add')])) ?>
  <?php else: ?>
  <?= bz_table_open(['Customer', 'Contact', ['Balance', 'right'], 'Status', '']) ?>
    <?php foreach ($customers as $c): $id = (int)$c['id']; $owes = (float)$c['balance'] > 0; ?>
    <tr class="<?= bz_tr_class() ?>" data-href="<?= e($url . '?action=view&id=' . $id) ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= e($url . '?action=view&id=' . $id) ?>" class="text-primary-strong hover:underline"><?= e($c['name']) ?></a></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($c['phone'] ?? '') ?: e($c['email'] ?? '-') ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> <?= $owes ? 'font-semibold text-danger-fg' : 'text-ink-2' ?>"><?= money($c['balance']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= $c['is_active'] ? bz_badge('Active', 'success') : bz_badge('Inactive') ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_link('View', $url . '?action=view&id=' . $id),
          bz_menu_button('Edit', bz_sheet_trigger('cust-edit-' . $id)),
          empty($c['erased_at']) ? bz_menu_post('Erase personal data', $url, ['action' => 'erase', 'id' => $id], ['confirm' => 'Erase the personal details of ' . $c['name'] . '? Their invoices and payments stay, with the name removed. This cannot be undone.', 'danger' => true]) : '',
          !$owes ? bz_menu_post('Delete customer', $url, ['action' => 'delete', 'id' => $id], ['confirm' => 'Delete ' . $c['name'] . '?', 'danger' => true]) : '',
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?= bz_sheet_open('cust-add', 'Add customer') ?>
  <form method="POST" id="cust-add-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="create">
    <?= bz_field('Name', bz_input('name', ['id' => 'c_name', 'required' => true, 'maxlength' => 160]), ['for' => 'c_name']) ?>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= bz_field('Phone', bz_input('phone', ['id' => 'c_phone', 'maxlength' => 60, 'type' => 'tel']), ['for' => 'c_phone']) ?>
      <?= bz_field('Email', bz_input('email', ['id' => 'c_email', 'type' => 'email', 'maxlength' => 200]), ['for' => 'c_email']) ?>
    </div>
    <?= bz_field('Address', bz_input('address', ['id' => 'c_addr', 'maxlength' => 400]), ['for' => 'c_addr']) ?>
    <?= bz_field('Credit limit (₦)', bz_input('credit_limit', ['id' => 'c_limit', 'type' => 'number', 'step' => '0.01', 'min' => '0', 'value' => '0', 'inputmode' => 'decimal', 'class' => 'text-right']), ['for' => 'c_limit']) ?>
  </form>
<?= bz_sheet_close(bz_button('Add customer', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cust-add-f"'])) ?>

<?php foreach ($customers as $c): $id = (int)$c['id']; ?>
<?= bz_sheet_open('cust-edit-' . $id, 'Edit customer') ?>
  <form method="POST" id="cust-edit-f-<?= $id ?>" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= $id ?>">
    <?= bz_field('Name', bz_input('name', ['id' => 'c_name_' . $id, 'required' => true, 'maxlength' => 160, 'value' => $c['name']]), ['for' => 'c_name_' . $id]) ?>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= bz_field('Phone', bz_input('phone', ['id' => 'c_phone_' . $id, 'maxlength' => 60, 'type' => 'tel', 'value' => $c['phone'] ?? '']), ['for' => 'c_phone_' . $id]) ?>
      <?= bz_field('Email', bz_input('email', ['id' => 'c_email_' . $id, 'maxlength' => 200, 'value' => $c['email'] ?? '']), ['for' => 'c_email_' . $id]) ?>
    </div>
    <?= bz_field('Address', bz_input('address', ['id' => 'c_addr_' . $id, 'maxlength' => 400, 'value' => $c['address'] ?? '']), ['for' => 'c_addr_' . $id]) ?>
    <?= bz_field('Credit limit (₦)', bz_input('credit_limit', ['id' => 'c_limit_' . $id, 'type' => 'number', 'step' => '0.01', 'min' => '0', 'value' => Money::input((int)$c['credit_limit']), 'inputmode' => 'decimal', 'class' => 'text-right']), ['for' => 'c_limit_' . $id]) ?>
    <?= bz_toggle('is_active', 'Active', ['checked' => (bool)$c['is_active'], 'hint' => 'Turn off to stop selling to this customer.']) ?>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cust-edit-f-' . $id . '"'])) ?>
<?php endforeach; ?>
