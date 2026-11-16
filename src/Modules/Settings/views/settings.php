<?php
// Settings page: one panel per section, editable settings only.
/** @var Bizlq\Core\Kernel\View $v */
$inputCls = 'w-full rounded-lg border border-line bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
?>
<?= ui_page_header('Settings', ['subtitle' => 'Rules for this business. Changes are recorded in the audit log.']) ?>
<?php if ($errors): ?>
  <div class="mb-6 rounded-xl border border-danger/30 bg-danger-bg px-4 py-3 text-sm text-danger" role="alert">
    <p class="font-bold">Nothing was saved. Please fix:</p>
    <ul class="mt-1 list-disc pl-5"><?php foreach ($errors as $msg): ?><li><?= $v->e($msg) ?></li><?php endforeach; ?></ul>
  </div>
<?php endif; ?>
<?php if ($brand !== null): ?>
<form id="brand" method="post" enctype="multipart/form-data" action="<?= $v->e(\Ims\Kernel\Urls::to('/settings/brand')) ?>" class="max-w-3xl mb-6 scroll-mt-4">
  <input type="hidden" name="csrf_token" value="<?= $v->e($csrf) ?>">
  <?= ui_panel_open(['title' => 'Branding']) ?>
    <p class="text-sm text-ink-3 mb-5">Shown on your order page and invoices.</p>
    <div class="space-y-5">
      <div class="flex items-center gap-4">
        <span class="w-16 h-16 rounded-xl border border-line bg-surface-2 flex items-center justify-center overflow-hidden shrink-0">
          <?php if ($brand['logo']): ?><img src="<?= $v->e(BASE_URL . '/' . $brand['logo']) ?>" alt="Your logo" class="max-w-full max-h-full object-contain"><?php else: ?><?= ui_icon('package', 'w-6 h-6 text-ink-3', 1.8) ?><?php endif; ?>
        </span>
        <div class="min-w-0">
          <label for="b_logo" class="block text-sm font-semibold text-ink">Logo</label>
          <input id="b_logo" type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="mt-1 block w-full text-sm text-ink-2 file:mr-3 file:min-h-[44px] file:rounded-lg file:border-0 file:bg-surface-2 file:px-4 file:font-semibold file:text-ink">
          <?php if ($brand['logo']): ?>
          <label class="mt-2 inline-flex items-center gap-2 min-h-[44px] text-sm text-ink-2"><input type="checkbox" name="remove_logo" value="1" class="h-5 w-5 rounded border-line"> Remove logo</label>
          <?php endif; ?>
        </div>
      </div>
      <div>
        <label for="b_color" class="block text-sm font-semibold text-ink">Brand colour</label>
        <div class="mt-1 flex items-center gap-3">
          <input id="b_color" type="color" name="brand_color" value="<?= $v->e($brand['color'] ?? '#0E9F6E') ?>" class="h-11 w-16 rounded-lg border border-line bg-surface p-1 cursor-pointer">
          <?php if ($brand['color']): ?><label class="inline-flex items-center gap-2 min-h-[44px] text-sm text-ink-2"><input type="checkbox" name="reset_color" value="1" class="h-5 w-5 rounded border-line"> Use the default colour</label><?php endif; ?>
        </div>
      </div>
      <div class="flex items-start gap-3">
        <?php if ($brand['enterprise']): ?><input type="hidden" name="brand_powered" value="0"><?php endif; ?>
        <input type="checkbox" id="b_powered" name="brand_powered" value="1" <?= $brand['powered'] ? 'checked' : '' ?> <?= $brand['enterprise'] ? '' : 'disabled' ?> class="mt-0.5 h-5 w-5 rounded border-line text-primary">
        <label for="b_powered" class="text-sm">
          <span class="font-semibold text-ink">Show "Powered by BIZLQ"</span>
          <?php if (!$brand['enterprise']): ?><span class="block text-ink-3">Enterprise can hide it.</span><?php endif; ?>
        </label>
      </div>
    </div>
    <div class="mt-6 flex justify-end"><?= ui_btn('Save branding', ['type' => 'submit']) ?></div>
  <?= ui_panel_close() ?>
</form>
<?php endif; ?>
<?php if (!$sections): ?>
  <?= ui_empty(['title' => 'No settings for you here', 'body' => 'Ask the business owner if you need a rule changed.']) ?>
<?php else: ?>
<form method="post" action="<?= $v->e(\Ims\Kernel\Urls::to('/settings')) ?>" class="space-y-6 max-w-3xl">
  <input type="hidden" name="csrf_token" value="<?= $v->e($csrf) ?>">
  <?php foreach ($sections as $section => $items): ?>
    <?= ui_panel_open(['title' => $section]) ?>
      <div class="space-y-5">
      <?php foreach ($items as $key => $s): $field = str_replace('.', '__', $key); $id = 's_' . $field; $bad = isset($errors[$key]); ?>
        <?php if ($s['type'] === 'bool'): ?>
          <div class="flex items-start gap-3">
            <input type="hidden" name="<?= $v->e($field) ?>" value="0">
            <input type="checkbox" id="<?= $v->e($id) ?>" name="<?= $v->e($field) ?>" value="1" <?= $s['value'] ? 'checked' : '' ?>
                   class="mt-1 h-4 w-4 rounded border-line text-primary focus:ring-primary/30">
            <label for="<?= $v->e($id) ?>" class="text-sm">
              <span class="font-semibold text-ink"><?= $v->e($s['label']) ?></span>
              <?php if ($s['help'] !== ''): ?><span class="block text-xs text-ink-3 mt-0.5"><?= $v->e($s['help']) ?></span><?php endif; ?>
            </label>
          </div>
        <?php elseif ($s['type'] === 'money'): ?>
          <?= ui_field('<input type="text" inputmode="decimal" id="' . $v->e($id) . '" name="' . $v->e($field) . '" value="'
              . $v->e(is_int($s['value']) ? number_format($s['value'] / 100, 2, '.', '') : (string)$s['value']) . '" class="' . $inputCls . ($bad ? ' border-danger' : '') . '"'
              . ($bad ? ' aria-invalid="true"' : '') . '>', ['label' => str_replace(' (kobo)', ' (naira)', $s['label']), 'for' => $id, 'hint' => $s['help']]) ?>
        <?php elseif ($s['type'] === 'enum'): ?>
          <?php $names = ['auto' => 'Automatic: opens and closes at midnight', 'daily' => 'Manual: you open and close each day', 'continuous' => 'Continuous, with a period lock (Enterprise)', 'simple' => 'Simple: product cost price', 'fifo' => 'FIFO: oldest stock first', 'average' => 'Average cost'];
                $opts = ''; foreach ($s['allowed'] as $o) $opts .= '<option value="' . $v->e($o) . '"' . ($o === $s['value'] ? ' selected' : '') . '>' . $v->e($names[$o] ?? $o) . '</option>'; ?>
          <?= ui_field('<select id="' . $v->e($id) . '" name="' . $v->e($field) . '" class="' . $inputCls . '">' . $opts . '</select>', ['label' => $s['label'], 'for' => $id, 'hint' => $s['help']]) ?>
        <?php else: ?>
          <?= ui_field('<input type="text" id="' . $v->e($id) . '" name="' . $v->e($field) . '" value="' . $v->e((string)$s['value']) . '" class="' . $inputCls . '">',
              ['label' => $s['label'], 'for' => $id, 'hint' => $s['help']]) ?>
        <?php endif; ?>
      <?php endforeach; ?>
      </div>
    <?= ui_panel_close() ?>
  <?php endforeach; ?>
  <div class="flex justify-end"><?= ui_btn('Save settings', ['type' => 'submit']) ?></div>
</form>
<?php endif; ?>
