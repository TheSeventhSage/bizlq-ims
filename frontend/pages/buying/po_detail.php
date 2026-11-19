<?php
// One purchase order: lines, receiving, and goods receipts.
/** @var array $po */
/** @var array $lines */
/** @var array $grns */
/** @var bool $canReceive */
/** @var array $statusTone */
$poUrl = BASE_URL . '/purchase_orders.php';
$sub   = 'Created ' . date('j M Y', strtotime($po['created_at'])) . ($po['expected_date'] ? ' · expected ' . date('j M Y', strtotime($po['expected_date'])) : '');
?>
<?= bz_page('PO #' . (int)$po['id'] . ' · ' . $po['supplier_name'], ['subtitle' => $sub, 'back' => [$poUrl, 'All purchase orders']]) ?>
<form method="POST" action="<?= e($poUrl) ?>">
  <?= CSRF::field() ?><input type="hidden" name="id" value="<?= (int)$po['id'] ?>">
  <?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden max-w-3xl', 'title' => 'Order lines', 'action' => bz_badge(ucfirst($po['status']), $statusTone[$po['status']] ?? 'neutral')]) ?>
    <?php require FRONTEND_PATH . '/pages/buying/po_receive.php'; ?>
    <div class="flex items-baseline justify-between gap-4 px-4 sm:px-5 py-4 border-t border-line bg-surface-2">
      <span class="text-base text-ink-2">Subtotal</span>
      <span class="text-2xl font-bold text-ink tabular-nums"><?= money((int)$po['subtotal']) ?></span>
    </div>
    <?php if ($canReceive): ?>
    <div class="border-t border-line p-4 sm:px-5 space-y-4">
      <div class="grid sm:grid-cols-2 gap-4">
        <?php if (Tier::feature('locations')): ?>
        <?= bz_field('Receive into', bz_select('location_id', array_column(LocationModel::all(null, true), 'name', 'id'), null, ['id' => 'po_loc']), ['for' => 'po_loc']) ?>
        <?php endif; ?>
        <?= bz_field('Receipt note', bz_input('note', ['id' => 'po_rnote', 'maxlength' => 255, 'placeholder' => 'Optional']), ['for' => 'po_rnote']) ?>
      </div>
      <div class="flex flex-col sm:flex-row sm:justify-end gap-3">
        <?= bz_button('Receive goods', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'name="action" value="receive"', 'class' => 'w-full sm:w-auto']) ?>
        <?php if ($po['status'] === 'draft'): ?>
        <?= bz_button('Mark as sent', ['type' => 'submit', 'variant' => 'secondary', 'size' => 'lg', 'attrs' => 'name="action" value="send"', 'class' => 'w-full sm:w-auto']) ?>
        <?php endif; ?>
        <?= bz_button('Cancel PO', ['type' => 'submit', 'variant' => 'secondary', 'size' => 'lg', 'attrs' => 'name="action" value="cancel" data-confirm="Cancel this purchase order?"', 'class' => 'w-full sm:w-auto']) ?>
      </div>
    </div>
    <?php endif; ?>
  <?= bz_card_close() ?>
</form>

<?php if ($grns): ?>
<div class="mt-6 max-w-3xl">
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden', 'title' => 'Goods receipts']) ?>
  <ul class="divide-y divide-line border-t border-line">
    <?php foreach ($grns as $g): ?>
    <li class="flex flex-wrap items-baseline justify-between gap-x-4 px-4 sm:px-5 py-3">
      <span class="text-base text-ink">GRN #<?= (int)$g['id'] ?><?= $g['note'] ? ' - ' . e($g['note']) : '' ?></span>
      <span class="text-sm text-ink-3"><?= e(date('j M Y H:i', strtotime($g['created_at']))) ?></span>
    </li>
    <?php endforeach; ?>
  </ul>
<?= bz_card_close() ?>
</div>
<?php endif; ?>
