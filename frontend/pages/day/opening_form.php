<?php
// Open the business day: count each product, explain any change.
$reasonOptions = ['' => 'Choose a reason'] + array_combine($reasons, $reasons);
?>
<?= bz_page('Open business day', ['subtitle' => 'Opening the day for ' . date('D, j M Y', strtotime($date)) . '.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <form method="POST">
    <?= CSRF::field() ?>
    <input type="hidden" name="record_date" value="<?= e($date) ?>">
    <?php if (empty($products)): ?>
    <?= bz_empty('No active products found.') ?>
    <?php else: ?>
    <div class="divide-y divide-line">
      <?php foreach ($products as $p):
        $pid = (int)$p['product_id'];
        $prefill = fmt_qty($p['suggested_quantity'], false);
      ?>
      <div class="px-4 sm:px-5 py-4" data-pid="<?= $pid ?>">
        <div class="flex items-baseline justify-between gap-3">
          <p class="min-w-0 font-semibold text-ink"><?= e($p['name']) ?> <span class="text-sm font-normal text-ink-3"><?= e($p['unit']) ?></span></p>
          <p class="shrink-0 text-sm text-ink-3">Current stock <span class="font-semibold text-ink tabular-nums"><?= fmt_qty($p['current_quantity']) ?></span></p>
        </div>
        <div class="mt-3 grid grid-cols-2 gap-3 sm:max-w-xl">
          <div>
            <input type="hidden" name="suggested[<?= $pid ?>]" value="<?= e($prefill) ?>">
            <?= bz_field('Opening quantity', bz_input('qty[' . $pid . ']', ['id' => 'oq-' . $pid, 'type' => 'number', 'step' => '0.0001', 'min' => '0', 'inputmode' => 'decimal', 'placeholder' => 'Not counted (' . $prefill . ')', 'value' => '', 'data-original' => $prefill, 'class' => 'opening-qty tabular-nums']), ['for' => 'oq-' . $pid]) ?>
          </div>
          <?= bz_field('Note', bz_input('notes[' . $pid . ']', ['id' => 'on-' . $pid, 'maxlength' => 500, 'placeholder' => 'Optional note']), ['for' => 'on-' . $pid]) ?>
        </div>
        <div class="reason-row hidden mt-3 rounded-lg bg-warning-bg p-3 space-y-3 sm:max-w-xl" data-reason-for="<?= $pid ?>">
          <?= bz_field('Reason for change', bz_select('reason[' . $pid . ']', $reasonOptions, null, ['id' => 'or-' . $pid, 'class' => 'reason-select w-full']), ['for' => 'or-' . $pid]) ?>
          <?= bz_field('Explanation', bz_textarea('custom_note[' . $pid . ']', '', ['id' => 'oe-' . $pid, 'rows' => 2, 'maxlength' => 500, 'placeholder' => 'Why the opening quantity differs from the suggested value']), ['for' => 'oe-' . $pid]) ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <div class="flex flex-col-reverse gap-3 border-t border-line p-4 sm:flex-row sm:justify-end sm:p-5">
      <?= bz_button('Cancel', ['href' => BASE_URL . '/index.php', 'variant' => 'secondary', 'class' => 'w-full sm:w-auto']) ?>
      <?= bz_button('Open business day', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </div>
    <?php endif; ?>
  </form>
<?= bz_card_close() ?>

<script nonce="<?= csp_nonce() ?>">
// Reveal reason fields when an opening quantity differs from suggested.
document.querySelectorAll('.opening-qty').forEach(input => {
  const toggle = () => {
    const original = parseFloat(input.dataset.original);
    const current  = parseFloat(input.value);
    const reasonRow = input.closest('[data-pid]').querySelector('.reason-row');
    const note = reasonRow.querySelector('textarea');
    const changed = !isNaN(current) && Math.abs(current - original) > 0.0001;
    reasonRow.classList.toggle('hidden', !changed);
    note.required = changed;
    reasonRow.querySelector("select").required = changed;
  };
  input.addEventListener('input', toggle);
  input.addEventListener('change', toggle);
});
</script>
