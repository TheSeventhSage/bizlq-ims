<?php
// Transfer history with a new-transfer sheet.
$canSend = count($locations) > 1;
$transfersUrl = BASE_URL . '/transfers.php';
$new = $canSend ? bz_button('New transfer', ['icon' => 'plus', 'attrs' => bz_sheet_trigger('tr-new'), 'class' => 'flex-1 sm:flex-none']) : '';
$count = '<p class="flex-1 text-base text-ink-2">' . number_format($result['pagination']['total']) . ((int)$result['pagination']['total'] === 1 ? ' transfer' : ' transfers') . '</p>';
$tones = ['in_transit' => ['In transit', 'warning'], 'cancelled' => ['Cancelled', 'neutral'], 'received' => ['Received', 'success']];
?>
<?= bz_page('Transfers', ['subtitle' => 'Move stock between your locations.']) ?>

<?php if (!$canSend): ?>
<p class="mb-4 rounded-lg bg-warning-bg px-4 py-3 text-base text-warning-fg" role="alert">Add another <a href="<?= BASE_URL ?>/locations.php" class="font-semibold underline">location</a> before you can transfer stock.</p>
<?php endif; ?>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($count, $new) ?>
  <?php if (!$result['data']): ?>
  <?= bz_empty('No transfers yet.', $canSend ? bz_button('Move stock', ['attrs' => bz_sheet_trigger('tr-new')]) : '') ?>
  <?php else: ?>
  <?= bz_table_open(['Date', 'Product', 'From → To', ['Qty', 'right'], 'Status', 'Note', '']) ?>
    <?php foreach ($result['data'] as $t): [$statusLabel, $statusTone] = $tones[$t['status']] ?? $tones['received']; ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e(date('j M Y', strtotime($t['created_at']))) ?></td>
      <td class="<?= bz_td_class('', 'title') ?> [overflow-wrap:anywhere]"><?= e($t['product_name']) ?></td>
      <td class="<?= bz_td_class() ?> text-ink"><?= e($t['from_name']) ?> <span class="text-ink-3">→</span> <?= e($t['to_name']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?>"><?= fmt_qty($t['quantity']) ?> <span class="text-sm font-normal text-ink-3"><?= e($t['unit']) ?></span></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($statusLabel, $statusTone) ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e($t['note'] ?? '') ?: '-' ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= $t['status'] === 'in_transit' ? bz_menu([
          bz_menu_post('Receive', $transfersUrl, ['action' => 'receive', 'id' => (int)$t['id']]),
          bz_menu_post('Cancel', $transfersUrl, ['action' => 'cancel', 'id' => (int)$t['id']], ['confirm' => 'Cancel this transfer and return the stock to ' . $t['from_name'] . '?', 'danger' => true]),
      ]) : '' ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($result['pagination'], $transfersUrl, 'transfers') ?>
  <?php endif; ?>
<?= bz_card_close() ?>

<?php if ($canSend):
    $productOpts = ['' => 'Choose…'];
    foreach ($products as $p) $productOpts[(int)$p['id']] = $p['name'];
    $fromOpts = [];
    foreach ($fromLocations as $l) $fromOpts[(int)$l['id']] = $l['name'];
    $toOpts = [];
    foreach ($locations as $l) $toOpts[(int)$l['id']] = $l['name'];
    $toSelected = array_key_exists(1, array_values($locations)) ? array_values($locations)[1]['id'] : null;
?>
<?= bz_sheet_open('tr-new', 'New transfer') ?>
  <form method="POST" id="tr-new-f" class="space-y-4">
    <?= CSRF::field() ?>
    <?= bz_field('Product', bz_select('product_id', $productOpts, '', ['id' => 'tr_product', 'required' => true]), ['for' => 'tr_product']) ?>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= bz_field('From', bz_select('from_location_id', $fromOpts, null, ['id' => 'tr_from', 'required' => true]), ['for' => 'tr_from']) ?>
      <?= bz_field('To', bz_select('to_location_id', $toOpts, $toSelected, ['id' => 'tr_to', 'required' => true]), ['for' => 'tr_to']) ?>
    </div>
    <?= bz_field('Quantity', bz_input('quantity', ['id' => 'tr_qty', 'type' => 'number', 'step' => '0.0001', 'min' => '0.0001', 'inputmode' => 'decimal', 'required' => true, 'class' => 'tabular-nums']), ['for' => 'tr_qty']) ?>
    <?= bz_field('Note', bz_input('note', ['id' => 'tr_note', 'maxlength' => 255, 'placeholder' => 'Optional']), ['for' => 'tr_note']) ?>
    <?= bz_toggle('instant', 'Move at once', ['hint' => 'Skip the in-transit step.']) ?>
  </form>
<?= bz_sheet_close(bz_button('Send', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="tr-new-f"'])) ?>
<?php endif; ?>
