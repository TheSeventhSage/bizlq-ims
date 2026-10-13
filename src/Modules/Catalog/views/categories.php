<?php
// Categories with product counts; add, rename, delete when empty.
/** @var Bizlq\Core\Kernel\View $v */
$in = 'rounded-lg border border-line bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
$hidden = '<input type="hidden" name="csrf_token" value="' . $v->e($csrf) . '">';
?>
<?= ui_page_header('Categories', ['subtitle' => 'Groups for your products.']) ?>
<?php if ($error): ?>
  <div class="mb-6 rounded-xl border border-danger/30 bg-danger-bg px-4 py-3 text-sm text-danger" role="alert"><?= $v->e($error) ?></div>
<?php endif; ?>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="<?= $canManage ? 'lg:col-span-2' : 'lg:col-span-3' ?>">
    <?= ui_panel_open(['pad' => false]) ?>
    <?php if (!$rows): ?>
      <?= ui_empty(['title' => 'No categories yet', 'body' => 'Add one to start adding products.']) ?>
    <?php else: ?>
      <?= ui_table_open([['label' => 'Category'], ['label' => 'Products', 'align' => 'right'], ['label' => '']], 'min-w-[420px]') ?>
      <?php foreach ($rows as $c): ?>
        <tr class="border-t border-line">
          <td class="px-4 py-3 text-sm"><span class="font-semibold text-ink"><?= $v->e($c['name']) ?></span><?php if ($c['description']): ?><span class="block text-xs text-ink-3"><?= $v->e($c['description']) ?></span><?php endif; ?></td>
          <td class="px-4 py-3 text-sm text-right tnum"><?= (int)$c['products'] ?></td>
          <td class="px-4 py-3 text-right whitespace-nowrap">
            <?php if ($canManage): ?>
            <details class="inline-block text-left">
              <summary class="cursor-pointer text-sm font-semibold text-primary">Edit</summary>
              <form method="post" action="<?= $v->e($url . '/' . (int)$c['id']) ?>" class="mt-2 grid gap-2 w-64">
                <?= $hidden ?>
                <input name="name" value="<?= $v->e($c['name']) ?>" maxlength="100" required class="<?= $in ?>" aria-label="Name">
                <input name="description" value="<?= $v->e($c['description'] ?? '') ?>" maxlength="500" class="<?= $in ?>" aria-label="Description">
                <?= ui_btn('Save', ['type' => 'submit', 'size' => 'sm']) ?>
              </form>
              <?php if ((int)$c['products'] === 0): ?>
              <form method="post" action="<?= $v->e($url . '/' . (int)$c['id'] . '/delete') ?>" class="mt-2" data-confirm="Delete the category <?= $v->e($c['name']) ?>?">
                <?= $hidden ?><?= ui_btn('Delete', ['type' => 'submit', 'size' => 'sm', 'variant' => 'danger']) ?>
              </form>
              <?php endif; ?>
            </details>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?= ui_table_close() ?>
    <?php endif; ?>
    <?= ui_panel_close() ?>
  </div>
  <?php if ($canManage): ?>
  <?= ui_panel_open(['title' => 'Add a category']) ?>
    <form method="post" action="<?= $v->e($url) ?>" class="space-y-4">
      <?= $hidden ?>
      <?= ui_field('<input id="c_name" name="name" maxlength="100" required value="' . $v->e($old['name'] ?? '') . '" class="w-full ' . $in . '">', ['label' => 'Name', 'for' => 'c_name', 'required' => true]) ?>
      <?= ui_field('<input id="c_desc" name="description" maxlength="500" value="' . $v->e($old['description'] ?? '') . '" class="w-full ' . $in . '">', ['label' => 'Description', 'for' => 'c_desc']) ?>
      <?= ui_btn('Add category', ['type' => 'submit']) ?>
    </form>
  <?= ui_panel_close() ?>
  <?php endif; ?>
</div>
