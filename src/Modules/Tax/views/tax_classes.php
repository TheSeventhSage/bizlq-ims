<?php
// Tax classes: kinds, rates, default, and which category uses which.
/** @var Bizlq\Core\Kernel\View $v */
$in = 'rounded-lg border border-line bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
$hidden = '<input type="hidden" name="csrf_token" value="' . $v->e($csrf) . '">';
$kindBadge = ['standard' => 'primary', 'zero_rated' => 'success', 'exempt' => 'neutral'];
?>
<?= ui_page_header('Tax classes', ['subtitle' => "Rates applied to your sales. A product uses its category's class unless it has its own."]) ?>
<?php if ($error): ?>
  <div class="mb-6 rounded-xl border border-danger/30 bg-danger-bg px-4 py-3 text-sm text-danger" role="alert"><?= $v->e($error) ?></div>
<?php endif; ?>
<div class="grid gap-6 lg:grid-cols-3">
  <div class="lg:col-span-2 space-y-6">
    <?= ui_panel_open(['title' => 'Classes', 'pad' => false]) ?>
    <?php if (!$classes): ?>
      <?= ui_empty(['title' => 'No tax classes yet', 'body' => 'Nothing is taxed until you add a class (for example Standard VAT, 7.5%) and assign it.']) ?>
    <?php else: ?>
      <?= ui_table_open([['label' => 'Name'], ['label' => 'Kind'], ['label' => 'Rate', 'align' => 'right'], ['label' => 'Used by'], ['label' => '']], 'min-w-[560px]') ?>
      <?php foreach ($classes as $c): ?>
        <tr class="border-t border-line">
          <td class="px-4 py-3 text-sm font-semibold text-ink"><?= $v->e($c['name']) ?><?= $c['is_default'] ? ' ' . ui_badge('Default', 'primary', false) : '' ?><?= $c['is_active'] ? '' : ' ' . ui_badge('Off', 'neutral', false) ?></td>
          <td class="px-4 py-3 text-sm"><?= ui_badge(ucfirst(str_replace('_', '-', $c['kind'])), $kindBadge[$c['kind']] ?? 'neutral') ?></td>
          <td class="px-4 py-3 text-sm text-right tnum"><?= $v->e(number_format((float)$c['rate'], 2)) ?>%</td>
          <td class="px-4 py-3 text-xs text-ink-3"><?= (int)$c['products'] ?> product(s), <?= (int)$c['categories'] ?> category(ies)</td>
          <td class="px-4 py-3 text-right whitespace-nowrap">
            <details class="inline-block text-left">
              <summary class="cursor-pointer text-sm font-semibold text-primary">Edit</summary>
              <form method="post" action="<?= $v->e($url . '/' . (int)$c['id']) ?>" class="mt-2 grid gap-2 w-64">
                <?= $hidden ?>
                <input name="name" value="<?= $v->e($c['name']) ?>" class="<?= $in ?>" aria-label="Name" maxlength="120" required>
                <select name="kind" class="<?= $in ?>" aria-label="Kind"><?php foreach ($kinds as $k => $label): ?><option value="<?= $k ?>" <?= $k === $c['kind'] ? 'selected' : '' ?>><?= $v->e($label) ?></option><?php endforeach; ?></select>
                <input name="rate" value="<?= $v->e((string)$c['rate']) ?>" inputmode="decimal" class="<?= $in ?>" aria-label="Rate in percent">
                <label class="text-xs text-ink-2"><input type="checkbox" name="is_default" value="1" <?= $c['is_default'] ? 'checked' : '' ?>> Default</label>
                <label class="text-xs text-ink-2"><input type="checkbox" name="is_active" value="1" <?= $c['is_active'] ? 'checked' : '' ?>> In use</label>
                <?= ui_btn('Save', ['type' => 'submit', 'size' => 'sm']) ?>
              </form>
              <form method="post" action="<?= $v->e($url . '/' . (int)$c['id'] . '/delete') ?>" class="mt-2" data-confirm="Delete the tax class <?= $v->e($c['name']) ?>?">
                <?= $hidden ?><?= ui_btn('Delete', ['type' => 'submit', 'size' => 'sm', 'variant' => 'danger']) ?>
              </form>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      <?= ui_table_close() ?>
    <?php endif; ?>
    <?= ui_panel_close() ?>

    <?php if ($categories && $classes): ?>
    <?= ui_panel_open(['title' => 'Categories', 'subtitle' => "Each category's products use this class unless a product has its own.", 'pad' => false]) ?>
      <?= ui_table_open([['label' => 'Category'], ['label' => 'Tax class']], 'min-w-[420px]') ?>
      <?php foreach ($categories as $cat): ?>
        <tr class="border-t border-line">
          <td class="px-4 py-3 text-sm text-ink"><?= $v->e($cat['name']) ?></td>
          <td class="px-4 py-3">
            <form method="post" action="<?= $v->e($url . '/categories') ?>" class="flex gap-2">
              <?= $hidden ?><input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
              <select name="tax_class_id" class="<?= $in ?>" aria-label="Tax class for <?= $v->e($cat['name']) ?>" data-autosubmit>
                <option value="0">No tax</option>
                <?php foreach ($classes as $c): ?><option value="<?= (int)$c['id'] ?>" <?= (int)$cat['tax_class_id'] === (int)$c['id'] ? 'selected' : '' ?>><?= $v->e($c['name']) ?></option><?php endforeach; ?>
              </select>
              <noscript><?= ui_btn('Set', ['type' => 'submit', 'size' => 'sm', 'variant' => 'ghost']) ?></noscript>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?= ui_table_close() ?>
    <?= ui_panel_close() ?>
    <?php endif; ?>
  </div>

  <?= ui_panel_open(['title' => 'Add a tax class']) ?>
    <form method="post" action="<?= $v->e($url) ?>" class="space-y-4">
      <?= $hidden ?>
      <?= ui_field('<input id="t_name" name="name" maxlength="120" required value="' . $v->e($old['name'] ?? '') . '" placeholder="Standard VAT" class="w-full ' . $in . '">', ['label' => 'Name', 'for' => 't_name', 'required' => true]) ?>
      <?php $okind = $old['kind'] ?? 'standard'; $opts = ''; foreach ($kinds as $k => $label) $opts .= '<option value="' . $k . '"' . ($k === $okind ? ' selected' : '') . '>' . $v->e($label) . '</option>'; ?>
      <?= ui_field('<select id="t_kind" name="kind" class="w-full ' . $in . '">' . $opts . '</select>', ['label' => 'Kind', 'for' => 't_kind', 'hint' => 'Zero-rated and exempt classes always charge 0%.']) ?>
      <?= ui_field('<input id="t_rate" name="rate" inputmode="decimal" value="' . $v->e($old['rate'] ?? '7.5') . '" class="w-full ' . $in . '">', ['label' => 'Rate (%)', 'for' => 't_rate']) ?>
      <label class="flex items-center gap-2 text-sm text-ink-2"><input type="checkbox" name="is_default" value="1"> Make this the default class</label>
      <?= ui_btn('Add tax class', ['type' => 'submit']) ?>
    </form>
  <?= ui_panel_close() ?>
</div>
