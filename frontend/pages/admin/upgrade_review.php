<?php
// Stage 3: what activating Enterprise will do, then confirm.
$rows = [
    ['Main location',        e($prev['main_location'])],
    ['Products assigned',    number_format($prev['product_count']) . ' → Main Location (quantities unchanged)'],
    ['Categories',           number_format($prev['category_count']) . ' classified'],
    ['Tax-classified',       number_format($prev['tax_classified']) . ' products'],
    ['Batch-tracked',        number_format($prev['batch_tracked']) . ' products'],
    ['Suppliers referenced', number_format($prev['supplier_count'])],
];
if ($prev['company'] !== '') array_unshift($rows, ['Company', e($prev['company'])]);
?>
<?= bz_page('Upgrade to Enterprise', ['subtitle' => "You'll keep running as normal - nothing changes until you confirm the final step.", 'back' => [BASE_URL . '/upgrade_enterprise.php?stage=enrich', 'Back']]) ?>
<?php require __DIR__ . '/upgrade_steps.php'; ?>
<form method="POST" class="max-w-3xl space-y-4" data-confirm="Activate Enterprise now? Your SMB data will be carried over and the tier will switch.">
  <?= CSRF::field() ?>
  <?= bz_card_open(['title' => 'Review your upgrade', 'note' => "Here's exactly what activating Enterprise will do. Nothing is applied until you confirm."]) ?>
    <?= bz_kv($rows) ?>
    <p class="mt-4 rounded-lg bg-info-bg px-4 py-3 text-sm text-info-fg">Historical sales and stock records stay exactly as they are - enterprise attributes apply going forward (FR-UPG-12). You can return to SMB later without losing anything.</p>
  <?= bz_card_close() ?>
  <div class="flex flex-col-reverse gap-3 sm:flex-row-reverse sm:justify-start">
    <?= bz_button('Activate Enterprise', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'name="action" value="commit"', 'class' => 'w-full sm:w-auto']) ?>
    <?= bz_button('Cancel', ['type' => 'submit', 'variant' => 'quiet', 'attrs' => 'name="action" value="abandon" formnovalidate', 'class' => 'w-full sm:w-auto']) ?>
  </div>
</form>
