<?php
// Count list; each row keeps its counted, note and difference.
/** @var array $products */
/** @var array $countLocs */
/** @var bool $restricted */
/** @var int|null $countLoc */
$locOpts = $restricted ? [] : ['' => 'The whole business (difference goes to Main)'];
foreach ($countLocs as $l) $locOpts[(int)$l['id']] = $l['name'];
$showLoc = count($countLocs) > 1 || $restricted;
$left = '';
if ($showLoc) {
    $left .= '<form method="GET" class="w-full sm:w-auto sm:min-w-[16rem]">'
           . bz_field('Count which location?', bz_select('location', $locOpts, $countLoc ?? '', ['id' => 'cc_loc', 'data-autosubmit' => true]), ['for' => 'cc_loc'])
           . '</form>';
}
if ($products) $left .= bz_search('cc-search', 'Find a product');
?>
<?= bz_page('Count stock', ['subtitle' => 'Count any products. Stock on hand is corrected by the difference.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden max-w-3xl']) ?>
  <?php if ($left !== ''): ?><?= bz_toolbar($left) ?><?php endif; ?>
  <?php if (empty($products)): ?>
  <?= bz_empty('No active products found.') ?>
  <?php else: ?>
  <form method="POST">
    <?= CSRF::field() ?>
    <?php if ($countLoc): ?><input type="hidden" name="location_id" value="<?= (int)$countLoc ?>"><?php endif; ?>
    <ul class="divide-y divide-line" id="cc-list">
      <?php foreach ($products as $p): ?>
      <li data-pid="<?= (int)$p['product_id'] ?>" data-onhand="<?= e((string)$p['current_quantity']) ?>" data-name="<?= e(mb_strtolower((string)$p['name'])) ?>" class="px-4 sm:px-5 py-3">
        <div class="flex items-center gap-4">
          <div class="flex-1 min-w-0">
            <p class="font-semibold text-ink [overflow-wrap:anywhere]"><?= e($p['name']) ?></p>
            <p class="text-sm text-ink-3">On hand <span class="tabular-nums"><?= fmt_qty($p['current_quantity']) ?></span> <?= e($p['unit']) ?></p>
          </div>
          <div class="w-28 shrink-0">
            <?= bz_input('counted[' . (int)$p['product_id'] . ']', ['type' => 'number', 'step' => '0.0001', 'min' => '0', 'inputmode' => 'decimal', 'placeholder' => 'Counted',
                'aria-label' => 'Counted: ' . $p['name'], 'data-onhand' => (string)$p['current_quantity'], 'class' => 'cc-input text-right tabular-nums']) ?>
          </div>
        </div>
        <div class="cc-more hidden mt-3 space-y-3">
          <p class="text-sm text-ink-2">Difference <span class="cc-diff font-semibold tabular-nums text-ink-2">-</span></p>
          <?= bz_input('note[' . (int)$p['product_id'] . ']', ['maxlength' => '500', 'placeholder' => 'Note (optional)', 'aria-label' => 'Note: ' . $p['name']]) ?>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
    <p id="cc-none" class="hidden px-5 py-6 text-base text-ink-3">No product matches that search.</p>
    <div class="flex border-t border-line p-4 sm:px-5 sm:justify-end">
      <?= bz_button('Record count', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
    </div>
  </form>
  <?php endif; ?>
<?= bz_card_close() ?>

<script nonce="<?= csp_nonce() ?>">
document.querySelectorAll('.cc-input').forEach(input => {
  const row = input.closest('[data-pid]');
  const more = row.querySelector('.cc-more');
  const cell = row.querySelector('.cc-diff');
  const handle = () => {
    const onhand = parseFloat(input.dataset.onhand) || 0;
    if (input.value === '') { more.classList.add('hidden'); cell.textContent = '-'; return; }
    more.classList.remove('hidden');
    const diff = (parseFloat(input.value) || 0) - onhand;
    cell.textContent = (diff > 0 ? '+' : '') + diff.toFixed(2);
    cell.className = 'cc-diff font-semibold tabular-nums ' +
      (diff > 0 ? 'text-success-fg' : diff < 0 ? 'text-danger-fg' : 'text-ink-2');
  };
  input.addEventListener('input', handle);
});
const ccSearch = document.getElementById('cc-search');
if (ccSearch) ccSearch.addEventListener('input', () => {
  const q = ccSearch.value.trim().toLowerCase();
  let shown = 0;
  document.querySelectorAll('#cc-list [data-pid]').forEach(li => {
    const hit = q === '' || li.dataset.name.includes(q);
    li.classList.toggle('hidden', !hit);
    if (hit) shown++;
  });
  document.getElementById('cc-none').classList.toggle('hidden', shown > 0);
});
</script>
