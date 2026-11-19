<?php
// Categories with product counts; add, rename, delete when empty.
/** @var Bizlq\Core\Kernel\View $v */
$hidden = '<input type="hidden" name="csrf_token" value="' . e($csrf) . '">';
$add = $canManage ? bz_button('Add a category', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('cat-add'), 'class' => 'flex-1 sm:flex-none']) : '';
$heads = ['Category', ['Products', 'right']];
if ($canManage) $heads[] = '';
?>
<?= bz_page('Categories', ['subtitle' => 'Groups for your products.']) ?>
<?php if ($error): ?>
<p class="mb-4 max-w-3xl rounded-lg bg-danger-bg px-4 py-3 text-base text-danger-fg" role="alert"><?= e($error) ?></p>
<?php endif; ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden max-w-3xl']) ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . count($rows) . (count($rows) === 1 ? ' category' : ' categories') . '</p>', $add) ?>
  <?php if (!$rows): ?>
  <?= bz_empty('No categories yet.', $add) ?>
  <?php else: ?>
  <?= bz_table_open($heads) ?>
    <?php foreach ($rows as $c): $id = (int)$c['id']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($c['name']) ?><?php if ($c['description']): ?><span class="hidden sm:block text-sm font-normal text-ink-3"><?= e($c['description']) ?></span><?php endif; ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= (int)$c['products'] ?></td>
      <?php if ($canManage): ?>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_button('Edit', bz_sheet_trigger('cat-edit-' . $id)),
          (int)$c['products'] === 0 ? bz_menu_post('Delete', $url . '/' . $id . '/delete', [], ['confirm' => 'Delete the category ' . $c['name'] . '?', 'danger' => true]) : '',
      ]) ?></td>
      <?php endif; ?>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if ($canManage): ?>
<?= bz_sheet_open('cat-add', 'Add a category') ?>
  <form method="post" action="<?= e($url) ?>" id="cat-add-f" class="space-y-4">
    <?= $hidden ?>
    <?= bz_field('Name', bz_input('name', ['id' => 'c_name', 'maxlength' => 100, 'required' => true, 'value' => $old['name'] ?? '']), ['for' => 'c_name']) ?>
    <?= bz_field('Description', bz_input('description', ['id' => 'c_desc', 'maxlength' => 500, 'value' => $old['description'] ?? '']), ['for' => 'c_desc']) ?>
  </form>
<?= bz_sheet_close(bz_button('Add a category', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cat-add-f"'])) ?>
<?php foreach ($rows as $c): $id = (int)$c['id']; ?>
<?= bz_sheet_open('cat-edit-' . $id, 'Edit category') ?>
  <form method="post" action="<?= e($url . '/' . $id) ?>" id="cat-edit-f-<?= $id ?>" class="space-y-4">
    <?= $hidden ?>
    <?= bz_field('Name', bz_input('name', ['id' => 'c_name_' . $id, 'maxlength' => 100, 'required' => true, 'value' => $c['name']]), ['for' => 'c_name_' . $id]) ?>
    <?= bz_field('Description', bz_input('description', ['id' => 'c_desc_' . $id, 'maxlength' => 500, 'value' => $c['description'] ?? '']), ['for' => 'c_desc_' . $id]) ?>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cat-edit-f-' . $id . '"'])) ?>
<?php endforeach; ?>
<?php endif; ?>
