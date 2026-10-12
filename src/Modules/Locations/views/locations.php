<?php
// Locations: the Main one first; stock held and transfer history shown.
/** @var Bizlq\Core\Kernel\View $v */
$in = 'rounded-lg border border-line bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
$hidden = '<input type="hidden" name="csrf_token" value="' . $v->e($csrf) . '">';
?>
<?= ui_page_header('Locations', ['subtitle' => 'Shops and stores that hold stock. The Main location holds whatever is not elsewhere.']) ?>
<?php if ($error): ?>
  <div class="mb-6 rounded-xl border border-danger/30 bg-danger-bg px-4 py-3 text-sm text-danger" role="alert"><?= $v->e($error) ?></div>
<?php endif; ?>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="lg:col-span-2">
    <?= ui_panel_open(['title' => 'Your locations', 'pad' => false]) ?>
    <?= ui_table_open([['label' => 'Name'], ['label' => 'Address'], ['label' => 'Stock held', 'align' => 'right'], ['label' => '']], 'min-w-[560px]') ?>
    <?php foreach ($locations as $l): $main = (int)$l['is_main'] === 1; ?>
      <tr class="border-t border-line">
        <td class="px-4 py-3 text-sm font-semibold text-ink"><?= $v->e($l['name']) ?><?= $main ? ' ' . ui_badge('Main', 'primary', false) : '' ?><?= (int)$l['is_active'] ? '' : ' ' . ui_badge('Off', 'neutral', false) ?></td>
        <td class="px-4 py-3 text-sm text-ink-2"><?= $v->e($l['address'] ?? '') ?></td>
        <td class="px-4 py-3 text-sm text-right tnum"><?= $main ? '<span class="text-ink-3">the rest</span>' : $v->e(rtrim(rtrim(number_format((float)$l['held'], 4, '.', ','), '0'), '.')) ?></td>
        <td class="px-4 py-3 text-right whitespace-nowrap">
          <details class="inline-block text-left">
            <summary class="cursor-pointer text-sm font-semibold text-primary">Edit</summary>
            <form method="post" action="<?= $v->e($url . '/' . (int)$l['id']) ?>" class="mt-2 grid gap-2 w-64">
              <?= $hidden ?>
              <input name="name" value="<?= $v->e($l['name']) ?>" class="<?= $in ?>" aria-label="Name" maxlength="120" required>
              <input name="address" value="<?= $v->e($l['address'] ?? '') ?>" class="<?= $in ?>" aria-label="Address" maxlength="255">
              <?php if (!$main): ?><label class="text-xs text-ink-2"><input type="checkbox" name="is_active" value="1" <?= (int)$l['is_active'] ? 'checked' : '' ?>> In use</label><?php else: ?><input type="hidden" name="is_active" value="1"><?php endif; ?>
              <?= ui_btn('Save', ['type' => 'submit', 'size' => 'sm']) ?>
            </form>
            <?php if (!$main): ?>
            <form method="post" action="<?= $v->e($url . '/' . (int)$l['id'] . '/delete') ?>" class="mt-2" data-confirm="Delete the location <?= $v->e($l['name']) ?>?">
              <?= $hidden ?><?= ui_btn('Delete', ['type' => 'submit', 'size' => 'sm', 'variant' => 'danger']) ?>
            </form>
            <?php endif; ?>
          </details>
        </td>
      </tr>
    <?php endforeach; ?>
    <?= ui_table_close() ?>
    <?= ui_panel_close() ?>
  </div>
  <?= ui_panel_open(['title' => 'Add a location']) ?>
    <form method="post" action="<?= $v->e($url) ?>" class="space-y-4">
      <?= $hidden ?>
      <?= ui_field('<input id="l_name" name="name" maxlength="120" required value="' . $v->e($old['name'] ?? '') . '" placeholder="Ikeja branch" class="w-full ' . $in . '">', ['label' => 'Name', 'for' => 'l_name', 'required' => true]) ?>
      <?= ui_field('<input id="l_addr" name="address" maxlength="255" value="' . $v->e($old['address'] ?? '') . '" class="w-full ' . $in . '">', ['label' => 'Address', 'for' => 'l_addr']) ?>
      <?= ui_btn('Add location', ['type' => 'submit']) ?>
    </form>
  <?= ui_panel_close() ?>
</div>
