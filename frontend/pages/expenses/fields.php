<?php
// Shared expense fields; $editExp is null when recording, $fid prefixes ids.
$catOpts = [];
foreach (ExpenseModel::CATEGORIES as $c) $catOpts[$c] = ExpenseModel::label($c);
$locOpts = [];
if (Tier::feature('locations')) foreach (LocationModel::all(null, true) as $loc) $locOpts[(int)$loc['id']] = $loc['name'];
$receipt = $editExp['receipt_path'] ?? '';
$sfx     = $editExp ? '-edit' : '';
?>
<div class="space-y-4">
  <?= bz_field('Category', bz_select('category', $catOpts, $editExp['category'] ?? array_key_first($catOpts), ['id' => $fid . '-cat', 'required' => true]), ['for' => $fid . '-cat']) ?>
  <div class="grid sm:grid-cols-2 gap-4">
    <?= bz_field('Amount (₦)', bz_input('amount', ['id' => $fid . '-amt', 'type' => 'number', 'step' => '0.01', 'min' => '0.01', 'inputmode' => 'decimal', 'required' => true,
        'value' => isset($editExp['amount']) ? Money::input((int)$editExp['amount']) : '']), ['for' => $fid . '-amt']) ?>
    <?= bz_field('Date', bz_input('expense_date', ['id' => $fid . '-date', 'type' => 'date', 'max' => date('Y-m-d'), 'value' => $editExp['expense_date'] ?? date('Y-m-d')]), ['for' => $fid . '-date']) ?>
  </div>
  <?= bz_field('Description', bz_textarea('description', $editExp['description'] ?? '', ['id' => $fid . '-desc', 'rows' => 2, 'maxlength' => 1000]), ['for' => $fid . '-desc']) ?>
  <?php ob_start(); ?>
    <?= bz_field('Paid from', bz_select('paid_from', ['drawer' => 'Cash drawer', 'bank' => 'Bank or transfer'], 'drawer', ['id' => 'paid_from' . $sfx]), ['for' => 'paid_from' . $sfx]) ?>
    <?php if ($locOpts): ?>
    <?= bz_field('Location', bz_select('location_id', $locOpts, null, ['id' => 'exp_loc' . $sfx]), ['for' => 'exp_loc' . $sfx]) ?>
    <?php endif; ?>
    <?php if ($receipt): ?>
    <a href="<?= BASE_URL ?>/<?= e($receipt) ?>" target="_blank" rel="noopener" class="block">
      <img src="<?= BASE_URL ?>/<?= e($receipt) ?>" alt="Current receipt" class="h-16 rounded-lg border border-line">
    </a>
    <?php endif; ?>
    <?= bz_field('Receipt', '<input id="' . e($fid) . '-rcp" type="file" name="receipt" accept=".jpg,.jpeg,.png,.webp" class="block w-full text-base text-ink-2 file:mr-3 file:h-11 file:px-4 file:rounded-lg file:border file:border-solid file:border-line file:bg-surface file:font-semibold file:text-ink">',
        ['for' => $fid . '-rcp', 'hint' => $receipt ? 'Upload a new file to replace the receipt above.' : 'Optional. JPG, PNG or WebP.']) ?>
  <?php $more = ob_get_clean(); ?>
  <?= bz_disclosure('More options', $more, (bool)$receipt) ?>
</div>
