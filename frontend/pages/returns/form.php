<?php
// Step 2 of a return: quantities, refund method and reason.
/** @var array $sale */
/** @var array $lines */
/** @var bool $anyLeft */
/** @var bool $hasCust */
/** @var array<int, list<string>> $serials */
$today    = date('Y-m-d');
$subtitle = 'Sold ' . date('j M Y', strtotime($sale['sale_date']))
          . ($sale['sale_date'] !== $today ? '. This return posts to today (' . date('j M Y') . ').' : '.');
$custName = $hasCust ? (CustomerModel::find((int)$sale['customer_id'])['name'] ?? 'the customer') : '';
?>
<?= bz_page('Return against sale #' . (int)$sale['id'], ['subtitle' => $subtitle, 'back' => [BASE_URL . '/returns.php?action=new', 'Choose a different sale']]) ?>

<?php if (!$anyLeft): ?>
<?= bz_card_open(['class' => 'max-w-2xl']) ?>
  <p class="text-base text-warning-fg">Every line on this sale has already been fully returned.</p>
<?= bz_card_close() ?>
<?php else: ?>
<form method="POST" class="max-w-3xl space-y-5">
  <?= CSRF::field() ?><input type="hidden" name="sale_id" value="<?= (int)$sale['id'] ?>">

  <?= bz_card_open(['title' => 'What is coming back', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <ul class="divide-y divide-line">
      <?php foreach ($lines as $l): $left = $l['returnable_qty'] > 0.005; ?>
      <li class="px-4 sm:px-5 py-3 <?= $left ? '' : 'opacity-50' ?>">
        <div class="flex items-center gap-4">
          <div class="flex-1 min-w-0">
            <p class="font-semibold text-ink [overflow-wrap:anywhere]"><?= e($l['product_name']) ?></p>
            <p class="text-sm text-ink-3"><?= money($l['net_unit_price']) ?> net each<?= (float)$l['tax_rate'] > 0 ? ' · ' . number_format((float)$l['tax_rate'], 2) . '% tax' : '' ?></p>
            <p class="text-sm text-ink-3 tabular-nums">Sold <?= fmt_qty($l['quantity']) ?> · returned <?= fmt_qty($l['returned_qty']) ?> · <span class="font-medium text-ink-2"><?= fmt_qty($l['returnable_qty']) ?> left</span></p>
          </div>
          <?php if ($left && empty($serials[(int)$l['id']])): ?>
          <div class="w-28 shrink-0">
            <?= bz_input('lines[' . (int)$l['id'] . '][quantity]', ['type' => 'number', 'step' => '0.0001', 'min' => '0', 'max' => (string)$l['returnable_qty'], 'inputmode' => 'decimal',
                'placeholder' => '0', 'aria-label' => 'Return quantity: ' . $l['product_name'], 'class' => 'text-right tabular-nums']) ?>
          </div>
          <?php endif; ?>
        </div>
        <?php if ($left && !empty($serials[(int)$l['id']])): ?>
        <fieldset class="mt-2">
          <legend class="text-sm font-medium text-ink-2">Which serial numbers came back?</legend>
          <?php foreach ($serials[(int)$l['id']] as $sn): ?>
          <label class="flex items-center gap-3 min-h-[44px] text-base font-mono text-ink"><input type="checkbox" name="lines[<?= (int)$l['id'] ?>][serials][]" value="<?= e($sn) ?>" class="h-5 w-5 rounded border-line"><?= e($sn) ?></label>
          <?php endforeach; ?>
        </fieldset>
        <?php endif; ?>
        <?php if ($left): ?>
        <div class="mt-1"><?= bz_check('lines[' . (int)$l['id'] . '][write_off]', 'Damaged: write off') ?></div>
        <?php endif; ?>
      </li>
      <?php endforeach; ?>
    </ul>
  <?= bz_card_close() ?>

  <?= bz_card_open() ?>
    <div class="space-y-4">
      <?php if ($hasCust): ?>
      <div>
        <p class="mb-1 text-sm font-medium text-ink-2">Refund method</p>
        <?= bz_segmented('refund_method', ['cash' => 'Cash refund', 'credit_note' => 'Credit note'], 'credit_note', 'Refund method') ?>
        <p class="mt-1 text-sm text-ink-3">A credit note offsets what <?= e($custName) ?> owes; any excess stays as credit.</p>
      </div>
      <?php else: ?>
      <div>
        <input type="hidden" name="refund_method" value="cash">
        <p class="mb-1 text-sm font-medium text-ink-2">Refund method</p>
        <p class="text-base text-ink">Cash refund</p>
        <p class="mt-1 text-sm text-ink-3">Credit notes need a customer. This was an anonymous sale.</p>
      </div>
      <?php endif; ?>
      <?= bz_field('Reason', bz_input('reason', ['id' => 'ret-reason', 'maxlength' => '255', 'placeholder' => 'e.g. Damaged on arrival']), ['for' => 'ret-reason']) ?>
    </div>
  <?= bz_card_close() ?>

  <div>
    <?= bz_button('Record return', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    <p class="mt-2 text-sm text-ink-3">Returned stock goes back into inventory. Today's revenue and cost of goods are reversed to match.</p>
  </div>
</form>
<?php endif; ?>
