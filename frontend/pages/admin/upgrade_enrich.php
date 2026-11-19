<?php
// Stage 2: tax, supplier, unit and batch settings per category.
$batchOpts = ['inherit' => 'Batch: inherit', 'yes' => 'Batch: yes', 'no' => 'Batch: no'];
?>
<?= bz_page('Upgrade to Enterprise', ['subtitle' => "You'll keep running as normal - nothing changes until you confirm the final step.", 'back' => [BASE_URL . '/upgrade_enterprise.php?stage=scaffold', 'Back']]) ?>
<?php require __DIR__ . '/upgrade_steps.php'; ?>
<form method="POST" class="max-w-3xl space-y-4">
  <?= CSRF::field() ?>
  <p class="text-base text-ink-2">Set enterprise attributes <strong>once per category</strong> - every product in it inherits them. Applied going forward; history is untouched.</p>

  <?php if (empty($catalog)): ?>
  <?= bz_card_open(['pad' => false]) ?><?= bz_empty('No active products to classify.') ?><?= bz_card_close() ?>
  <?php else: foreach ($catalog as $cat):
    $cid  = $cat['category_id'];
    $cdef = $data['enrichment']['categories'][(string)$cid] ?? [];
    $n    = count($cat['products']);
  ?>
  <?= bz_card_open(['title' => $cat['category_name'], 'note' => $n . ' product' . ($n === 1 ? '' : 's')]) ?>
    <div class="grid gap-4 sm:grid-cols-3">
      <?= bz_field('Tax class', bz_input('cat_tax[' . $cid . ']', ['id' => 'ct_' . $cid, 'maxlength' => 60, 'value' => $cdef['tax_class'] ?? '', 'placeholder' => 'e.g. Standard VAT']), ['for' => 'ct_' . $cid]) ?>
      <?= bz_field('Default supplier', bz_input('cat_supplier[' . $cid . ']', ['id' => 'cs_' . $cid, 'maxlength' => 120, 'value' => $cdef['default_supplier'] ?? '', 'placeholder' => 'e.g. Acme']), ['for' => 'cs_' . $cid]) ?>
      <?= bz_field('Base unit', bz_input('cat_uom[' . $cid . ']', ['id' => 'cu_' . $cid, 'maxlength' => 40, 'value' => $cdef['base_uom'] ?? '', 'placeholder' => 'e.g. piece']), ['for' => 'cu_' . $cid]) ?>
    </div>
    <div class="mt-3"><?= bz_toggle('cat_batch[' . $cid . ']', 'Batch-tracked', ['checked' => !empty($cdef['batch_tracked'])]) ?></div>
    <?php ob_start(); foreach ($cat['products'] as $p): $pid = $p['product_id']; $ov = $data['enrichment']['overrides'][(string)$pid] ?? [];
      $bv = array_key_exists('batch_tracked', $ov) ? ($ov['batch_tracked'] ? 'yes' : 'no') : 'inherit'; ?>
    <div class="space-y-2">
      <p class="text-base font-semibold text-ink"><?= e($p['product_name']) ?></p>
      <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <?= bz_input('ov_tax[' . $pid . ']', ['maxlength' => 60, 'value' => $ov['tax_class'] ?? '', 'placeholder' => 'Tax (inherit)', 'aria-label' => 'Tax class for ' . $p['product_name']]) ?>
        <?= bz_input('ov_supplier[' . $pid . ']', ['maxlength' => 120, 'value' => $ov['default_supplier'] ?? '', 'placeholder' => 'Supplier (inherit)', 'aria-label' => 'Supplier for ' . $p['product_name']]) ?>
        <?= bz_input('ov_uom[' . $pid . ']', ['maxlength' => 40, 'value' => $ov['base_uom'] ?? '', 'placeholder' => 'Unit (inherit)', 'aria-label' => 'Unit for ' . $p['product_name']]) ?>
        <?= bz_select('ov_batch[' . $pid . ']', $batchOpts, $bv, ['aria-label' => 'Batch tracking for ' . $p['product_name']]) ?>
      </div>
    </div>
    <?php endforeach; $overrides = ob_get_clean(); ?>
    <div class="mt-2"><?= bz_disclosure('Override individual products', $overrides) ?></div>
  <?= bz_card_close() ?>
  <?php endforeach; endif; ?>

  <div class="flex justify-end">
    <?= bz_button('Review', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'name="action" value="save_enrich"', 'class' => 'w-full sm:w-auto']) ?>
  </div>
</form>
