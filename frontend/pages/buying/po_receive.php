<?php
// Order lines with receive inputs, shared by the order page.
/** @var array $lines */
/** @var bool $canReceive */
?>
<ul class="divide-y divide-line border-t border-line">
  <?php foreach ($lines as $l):
      $out    = (float)$l['quantity_ordered'] - (float)$l['quantity_received'];
      $factor = (float)($l['uom_factor'] ?? 1);
      $lid    = (int)$l['id'];
  ?>
  <li class="px-4 sm:px-5 py-3">
    <div class="flex items-start gap-4">
      <div class="flex-1 min-w-0">
        <p class="font-semibold text-ink [overflow-wrap:anywhere]"><?= e($l['product_name']) ?> <span class="text-sm font-normal text-ink-3"><?= e($l['unit']) ?></span></p>
        <p class="text-sm text-ink-3">
          Ordered <span class="tabular-nums"><?= fmt_qty($l['quantity_ordered']) ?></span> ·
          Received <span class="tabular-nums"><?= fmt_qty($l['quantity_received']) ?></span> ·
          <span class="tabular-nums"><?= money((int)$l['unit_cost']) ?></span> each
        </p>
      </div>
      <?php if ($canReceive): ?>
      <div class="w-28 shrink-0">
        <?php if ($out > 0.0001): ?>
        <?= bz_input('recv[' . $lid . ']', ['type' => 'number', 'step' => '0.0001', 'min' => '0', 'max' => (string)$out, 'inputmode' => 'decimal', 'placeholder' => '0',
            'aria-label' => 'Receive now: ' . $l['product_name'], 'class' => 'text-right tabular-nums']) ?>
        <p class="mt-1 text-sm text-ink-3 text-right tabular-nums">of <?= number_format($out, 2) ?><?= $factor != 1.0 ? ' × ' . rtrim(rtrim(number_format($factor, 2), '0'), '.') : '' ?></p>
        <?php else: ?>
        <div class="h-11 flex items-center justify-end"><?= bz_badge('Done', 'success') ?></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php if ($canReceive && $out > 0.0001 && BatchModel::isTracked((int)$l['product_id'])): ?>
    <div class="mt-3 grid grid-cols-2 gap-3">
      <?= bz_field('Batch code', bz_input('batch[' . $lid . '][code]', ['maxlength' => 80, 'id' => 'bc_' . $lid]), ['for' => 'bc_' . $lid]) ?>
      <?= bz_field('Expiry date', bz_input('batch[' . $lid . '][expiry]', ['type' => 'date', 'id' => 'be_' . $lid]), ['for' => 'be_' . $lid]) ?>
    </div>
    <?php endif; ?>
  </li>
  <?php endforeach; ?>
</ul>
