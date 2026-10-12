<?php
// Settings page: one panel per section; only settings the user may change.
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
          <?php $opts = ''; foreach ($s['allowed'] as $o) $opts .= '<option value="' . $v->e($o) . '"' . ($o === $s['value'] ? ' selected' : '') . '>' . $v->e($o) . '</option>'; ?>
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
