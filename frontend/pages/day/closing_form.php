<?php
// Close the business day: count, see the variance, explain differences.
$reasonOptions = ['' => 'Choose a reason'] + array_combine($reasons, $reasons);
?>
<?= bz_page('Close business day', ['subtitle' => 'Closing the day for ' . date('D, j M Y', strtotime($date)) . '. Counting is optional.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <form method="POST" data-confirm="Close this business day? Your counts are saved and any differences are posted to your stock. Sales stay locked until you open a new day." data-confirm-ok="Yes, close the day">
    <?= CSRF::field() ?>
    <input type="hidden" name="record_date" value="<?= e($date) ?>">
    <?php if (empty($products)): ?>
    <?= bz_empty('No active products found.') ?>
    <?php else: ?>
    <div class="divide-y divide-line" id="closing-tbody">
      <?php foreach ($products as $p):
        $pid = (int)$p['product_id'];
        $variance = $p['variance'] ?? ($p['physical_quantity'] !== null ? $p['physical_quantity'] - $p['expected_qty'] : null);
        $tone = $variance === null ? 'text-ink-3' : ($variance > 0 ? 'text-success-fg' : ($variance < 0 ? 'text-danger-fg' : 'text-ink-3'));
        $prefill = $p['physical_quantity'] !== null ? fmt_qty($p['physical_quantity'], false) : '';
      ?>
      <div class="px-4 sm:px-5 py-4" data-pid="<?= $pid ?>" data-expected="<?= $p['expected_qty'] ?>">
        <div class="flex items-baseline justify-between gap-3">
          <p class="min-w-0 font-semibold text-ink"><?= e($p['name']) ?> <span class="text-sm font-normal text-ink-3"><?= e($p['unit']) ?></span></p>
          <p class="shrink-0 text-sm text-ink-3">Variance <span class="variance-display font-semibold tabular-nums <?= $tone ?>"><?= $variance !== null ? ($variance > 0 ? '+' : '') . fmt_qty($variance) : '-' ?></span></p>
        </div>
        <?php $other = (float)$p['expected_qty'] - (float)$p['opening_qty'] + (float)$p['sold_qty']; ?>
        <p class="mt-1 text-sm text-ink-3 tabular-nums">Opening <?= fmt_qty($p['opening_qty']) ?> − Sold <?= fmt_qty($p['sold_qty']) ?><?php if (abs($other) >= 0.00005): ?> <?= $other > 0 ? '+' : '−' ?> Other changes <?= fmt_qty(abs($other)) ?><?php endif; ?> = Expected <span class="font-semibold text-ink"><?= fmt_qty($p['expected_qty']) ?></span></p>
        <div class="mt-3 grid grid-cols-2 gap-3 sm:max-w-xl">
          <div>
            <input type="hidden" name="expected_qty[<?= $pid ?>]" value="<?= $p['expected_qty'] ?>">
            <?= bz_field('Physical count', bz_input('physical_qty[' . $pid . ']', ['id' => 'cq-' . $pid, 'type' => 'number', 'step' => '0.0001', 'min' => '0', 'inputmode' => 'decimal', 'placeholder' => 'Not counted', 'value' => $prefill, 'data-expected' => $p['expected_qty'], 'class' => 'variance-input tabular-nums']), ['for' => 'cq-' . $pid]) ?>
          </div>
          <?= bz_field('Note', bz_input('notes[' . $pid . ']', ['id' => 'cn-' . $pid, 'maxlength' => 500, 'placeholder' => 'Explain variance']), ['for' => 'cn-' . $pid]) ?>
        </div>
        <div class="reason-row hidden mt-3 rounded-lg bg-warning-bg p-3 space-y-3 sm:max-w-xl" data-reason-for="<?= $pid ?>">
          <?= bz_field('Reason for variance', bz_select('reason[' . $pid . ']', $reasonOptions, null, ['id' => 'cr-' . $pid, 'class' => 'reason-select w-full']), ['for' => 'cr-' . $pid]) ?>
          <?= bz_field('Explanation', bz_textarea('custom_note[' . $pid . ']', '', ['id' => 'ce-' . $pid, 'rows' => 2, 'maxlength' => 500, 'placeholder' => 'Why the physical count differs from expected']), ['for' => 'ce-' . $pid]) ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="flex flex-col-reverse gap-3 border-t border-line p-4 sm:flex-row sm:justify-end sm:p-5">
      <?= bz_button('Cancel', ['href' => BASE_URL . '/index.php', 'variant' => 'secondary', 'class' => 'w-full sm:w-auto']) ?>
      <?= bz_button('Close business day', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </div>
    <?php endif; ?>
  </form>
<?= bz_card_close() ?>

<script nonce="<?= csp_nonce() ?>">
// Live variance, and reveal reason fields when the count differs.
document.querySelectorAll('.variance-input').forEach(input => {
  const tones = ['text-success-fg', 'text-danger-fg', 'text-ink-3'];
  const handle = () => {
    const row = input.closest('[data-pid]');
    const cell = row.querySelector('.variance-display');
    const reasonRow = row.querySelector('.reason-row');
    const note = reasonRow.querySelector('textarea');
    const counted = input.value !== '';
    const variance = (parseFloat(input.value) || 0) - (parseFloat(input.dataset.expected) || 0);
    cell.textContent = counted ? (variance > 0 ? '+' : '') + String(+variance.toFixed(4)) : '-';
    cell.classList.remove(...tones);
    cell.classList.add(!counted || variance === 0 ? 'text-ink-3' : variance > 0 ? 'text-success-fg' : 'text-danger-fg');
    const differs = counted && Math.abs(variance) > 0.0001;
    reasonRow.classList.toggle('hidden', !differs);
    note.required = differs;
    reasonRow.querySelector("select").required = differs;
  };
  input.addEventListener('input', handle);
  input.addEventListener('change', handle);
});
</script>
