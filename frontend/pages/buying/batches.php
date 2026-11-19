<?php
// Batch list with expiry alerts and a sheet to add an opening batch.
/** @var array $expiring */
/** @var array $result */
/** @var array $pg */
/** @var array $tracked */
$batchUrl = BASE_URL . '/batches.php';
$add = $tracked ? bz_button('Opening batch', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('batch-add'), 'class' => 'flex-1 sm:flex-none']) : '';
?>
<?= bz_page('Batches & expiry', ['subtitle' => 'Batch-tracked stock, consumed first-expiry-first-out.']) ?>

<?php if ($expiring): ?>
<div class="mb-4 rounded-2xl bg-warning-bg p-4 sm:p-5 text-warning-fg" role="status">
  <p class="font-semibold"><?= count($expiring) ?> batch<?= count($expiring) === 1 ? '' : 'es' ?> at or near expiry</p>
  <ul class="mt-2 space-y-2 text-base">
    <?php foreach ($expiring as $b): $d = (int)$b['days_left']; ?>
    <li>
      <strong><?= e($b['product_name']) ?></strong> - batch <?= e($b['code']) ?>, <?= fmt_qty((float)$b['quantity_remaining']) ?> <?= e($b['unit']) ?>,
      <?= $d < 0 ? '<span class="font-semibold">expired ' . abs($d) . 'd ago</span>' : ($d === 0 ? '<span class="font-semibold">expires today</span>' : 'expires in ' . $d . 'd') ?>
      (<?= e(date('j M Y', strtotime($b['expiry_date']))) ?>)
    </li>
    <?php endforeach; ?>
  </ul>
</div>
<?php endif; ?>

<?php if (!$tracked): ?>
<div class="mb-4 max-w-3xl"><?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_empty('No products are batch-tracked yet. Turn on batch tracking for a product on the Units & Barcodes page.', bz_button('Units & barcodes', ['href' => BASE_URL . '/product_units.php', 'variant' => 'secondary'])) ?>
<?= bz_card_close() ?></div>
<?php endif; ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if ($add !== ''): ?><?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . number_format((int)$pg['total']) . ((int)$pg['total'] === 1 ? ' batch' : ' batches') . '</p>', $add) ?><?php endif; ?>
  <?php if (!$result['data']): ?>
  <?= bz_empty('No batches yet.') ?>
  <?php else: ?>
  <?= bz_table_open(['Product', 'Batch', 'Expiry', ['Remaining', 'right'], ['Received', 'right']]) ?>
    <?php foreach ($result['data'] as $b): $d = $b['expiry_date'] !== null ? (int)$b['days_left'] : null; ?>
    <tr class="<?= bz_tr_class() ?><?= (float)$b['quantity_remaining'] <= 0 ? ' opacity-50' : '' ?>">
      <td class="<?= bz_td_class('', 'title') ?> [overflow-wrap:anywhere]"><?= e($b['product_name']) ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?> font-mono"><?= e($b['code']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>">
        <?php if ($b['expiry_date'] === null): ?><span class="text-ink-3">-</span>
        <?php else: $when = date('j M Y', strtotime($b['expiry_date'])); ?>
          <?php if ($d < 0): ?><?= bz_badge($when . ' (expired)', 'danger') ?>
          <?php elseif ($d <= 30): ?><?= bz_badge($when . ' (' . $d . 'd)', 'warning') ?>
          <?php else: ?><span class="text-ink-2"><?= e($when) ?></span><?php endif; ?>
        <?php endif; ?>
      </td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= fmt_qty((float)$b['quantity_remaining']) ?> <span class="text-sm font-normal text-ink-3"><?= e($b['unit']) ?></span></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= fmt_qty((float)$b['quantity_received']) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $batchUrl, 'batches') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if ($tracked): ?>
<?= bz_sheet_open('batch-add', 'Add an opening batch') ?>
  <form method="POST" action="<?= e($batchUrl) ?>" id="batch-add-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="add_batch">
    <?= bz_field('Product', bz_select('product_id', ['' => 'Choose…'] + array_column($tracked, 'name', 'id'), '', ['id' => 'b_product', 'required' => true]), ['for' => 'b_product']) ?>
    <?= bz_field('Batch code', bz_input('code', ['id' => 'b_code', 'required' => true, 'maxlength' => 80]), ['for' => 'b_code']) ?>
    <?= bz_field('Expiry', bz_input('expiry_date', ['id' => 'b_exp', 'type' => 'date']), ['for' => 'b_exp']) ?>
    <div class="grid grid-cols-2 gap-3">
      <?= bz_field('Quantity', bz_input('quantity', ['id' => 'b_qty', 'type' => 'number', 'step' => '0.0001', 'min' => '0.0001', 'required' => true, 'inputmode' => 'decimal', 'class' => 'text-right tabular-nums']), ['for' => 'b_qty']) ?>
      <?= bz_field('Unit cost', bz_input('unit_cost', ['id' => 'b_cost', 'type' => 'number', 'step' => '0.01', 'min' => '0', 'value' => '0', 'inputmode' => 'decimal', 'class' => 'text-right tabular-nums']), ['for' => 'b_cost']) ?>
    </div>
    <p class="text-sm text-ink-3">Adds stock to this product (a typed adjustment). For received goods, use Purchasing instead.</p>
  </form>
<?= bz_sheet_close(bz_button('Add batch', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="batch-add-f"'])) ?>
<?php endif; ?>
