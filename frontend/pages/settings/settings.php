<?php
// Settings: one group at a time, each saved by itself.
/** @var Bizlq\Core\Kernel\View $v */
$groupOf = ['Business day' => 'day', 'Tax' => 'sales', 'Returns' => 'sales', 'Customers' => 'sales', 'Online orders' => 'sales', 'Cash-up' => 'cash', 'Stock' => 'stock', 'Security' => 'security'];
$meta = [
    'branding' => ['Branding', 'Logo and colour on receipts'], 'day' => ['Business day', 'How each day opens and closes'],
    'sales' => ['Sales', 'VAT, refunds and credit'], 'cash' => ['Cash-up', 'Float and differences'],
    'stock' => ['Stock', 'How cost is worked out'], 'security' => ['Security', 'Two-step sign-in'],
];
$groups = [];
foreach ($sections as $section => $items) {
    $g = $groupOf[$section] ?? strtolower(preg_replace('/[^a-z0-9]+/i', '-', $section));
    $meta[$g] ??= [$section, ''];
    $groups[$g] = ($groups[$g] ?? []) + $items;
}
$nav = [];
foreach ($meta as $g => $m) if (($g === 'branding' && $brand !== null) || isset($groups[$g])) $nav[$g] = $m;
$asked = is_string($_GET['s'] ?? null) ? $_GET['s'] : '';
if ($errors) foreach ($groups as $g => $items) if (array_intersect_key($errors, $items)) { $asked = $g; break; }
$chosen = isset($nav[$asked]);
$cur = $chosen ? $asked : (string)array_key_first($nav);
$base = \Ims\Kernel\Urls::to('/settings');
$names = ['auto' => 'Automatic: opens and closes at midnight', 'daily' => 'Manual: you open and close each day', 'continuous' => 'Continuous, with a period lock (Enterprise)',
          'simple' => 'Simple: product cost price', 'fifo' => 'FIFO: oldest stock first', 'average' => 'Average cost'];
?>
<?= bz_page('Settings', ['subtitle' => 'Rules for this business. Changes are recorded in the audit log.']) ?>
<?php if (!$nav): ?>
<?= bz_card_open(['pad' => false]) . bz_empty('No settings for you here. Ask the business owner if you need a rule changed.') . bz_card_close() ?>
<?php else: ?>
<?= bz_sections($nav, $cur, $chosen, $base) ?>
<?php if ($brand !== null): ?>
<form id="brand" method="post" enctype="multipart/form-data" action="<?= e(\Ims\Kernel\Urls::to('/settings/brand')) ?>"<?= $cur === 'branding' ? '' : ' class="hidden"' ?>>
  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
  <?= bz_section_open('Branding') ?>
    <p class="text-sm text-ink-3">Shown on your order page, receipts and invoices.</p>
    <div class="mt-6 space-y-6 max-w-md">
      <div>
        <label for="b_logo" class="block mb-1 text-sm font-medium text-ink-2">Logo</label>
        <div class="flex items-center gap-4">
          <span class="w-16 h-16 rounded-xl border border-line bg-surface-2 flex items-center justify-center overflow-hidden shrink-0">
            <?php if ($brand['logo']): ?><img src="<?= e(BASE_URL . '/' . $brand['logo']) ?>" alt="Your logo" class="max-w-full max-h-full object-contain"><?php else: ?><?= ui_icon('box', 'w-6 h-6 text-ink-3', 1.8) ?><?php endif; ?>
          </span>
          <div class="min-w-0">
            <input id="b_logo" type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="block w-full text-base text-ink-2 file:mr-3 file:h-11 file:px-4 file:rounded-lg file:border file:border-solid file:border-line file:bg-surface file:font-semibold file:text-ink">
            <p class="mt-1 text-sm text-ink-3">PNG, JPG or WebP.</p>
          </div>
        </div>
        <?php if ($brand['logo']) echo bz_check('remove_logo', 'Remove logo'); ?>
      </div>
      <div>
        <label for="b_color" class="block mb-1 text-sm font-medium text-ink-2">Brand colour</label>
        <input id="b_color" type="color" name="brand_color" value="<?= e($brand['color'] ?? '#0E9F6E') ?>" class="h-11 w-20 rounded-lg border border-line bg-surface p-1 cursor-pointer">
        <?php if ($brand['color']) echo bz_check('reset_color', 'Use the default colour'); ?>
      </div>
      <?= bz_toggle('brand_powered', 'Show "Powered by BIZLQ"', ['id' => 'b_powered', 'checked' => (bool)$brand['powered'], 'disabled' => !$brand['enterprise'],
            'hint' => $brand['enterprise'] ? '' : 'Enterprise can hide it.'] + ($brand['enterprise'] ? ['off' => 0] : [])) ?>
    </div>
  <?= bz_section_close() ?>
  <?= bz_sections_footer(bz_button('Save branding', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto'])) ?>
</form>
<?php endif; ?>
<?php if ($groups): ?>
<form method="post" action="<?= e($base . '?s=' . $cur) ?>"<?= $cur === 'branding' ? ' class="hidden"' : '' ?>>
  <input type="hidden" name="csrf_token" value="<?= e($csrf) ?>">
  <?php foreach ($groups as $g => $items): ?>
  <?= bz_section_open($nav[$g][0], $g === $cur) ?>
    <?php if ($errors && $g === $cur): ?>
    <div class="mt-3 rounded-lg bg-danger-bg px-4 py-3 text-base text-danger-fg" role="alert">
      <p class="font-semibold">Nothing was saved. Please fix:</p>
      <ul class="mt-1 list-disc pl-5"><?php foreach ($errors as $msg): ?><li><?= e($msg) ?></li><?php endforeach; ?></ul>
    </div>
    <?php endif; ?>
    <div class="mt-4 space-y-6 max-w-md">
    <?php foreach ($items as $key => $s): $field = str_replace('.', '__', $key); $id = 's_' . $field; $bad = isset($errors[$key]) ? (string)$errors[$key] : ''; ?>
      <?php if ($s['type'] === 'bool'): ?>
      <?= bz_toggle($field, $s['label'], ['id' => $id, 'checked' => (bool)$s['value'], 'off' => 0, 'hint' => $s['help']]) ?>
      <?php elseif ($s['type'] === 'money'): ?>
      <?= bz_field(str_replace(' (kobo)', ' (naira)', $s['label']) . ' (₦)', bz_input($field, ['id' => $id, 'inputmode' => 'decimal', 'aria-invalid' => $bad !== '' ? 'true' : null,
            'value' => is_int($s['value']) ? number_format($s['value'] / 100, 2, '.', '') : (string)$s['value']]), ['for' => $id, 'hint' => $s['help'], 'error' => $bad]) ?>
      <?php elseif ($s['type'] === 'enum'): ?>
      <?php $opts = []; foreach ($s['allowed'] as $o) $opts[$o] = $names[$o] ?? $o; ?>
      <?= bz_field($s['label'], bz_select($field, $opts, $s['value'], ['id' => $id]), ['for' => $id, 'hint' => $s['help'], 'error' => $bad]) ?>
      <?php elseif ($s['type'] === 'int'): ?>
      <?= bz_field($s['label'], bz_input($field, ['id' => $id, 'type' => 'number', 'inputmode' => 'numeric', 'min' => $s['min'] ?? null, 'max' => $s['max'] ?? null, 'value' => (string)$s['value'], 'aria-invalid' => $bad !== '' ? 'true' : null]), ['for' => $id, 'hint' => $s['help'], 'error' => $bad]) ?>
      <?php else: ?>
      <?= bz_field($s['label'], bz_input($field, ['id' => $id, 'value' => (string)$s['value']]), ['for' => $id, 'hint' => $s['help'], 'error' => $bad]) ?>
      <?php endif; ?>
    <?php endforeach; ?>
    </div>
  <?= bz_section_close() ?>
  <?php endforeach; ?>
  <?= bz_sections_footer(bz_button('Save settings', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto'])) ?>
</form>
<?php endif; ?>
<?= bz_sections_close() ?>
<?php endif; ?>
