<?php
// Purchase order list with status and totals.
/** @var array $result */
/** @var array $pg */
/** @var array $statusTone */
$poUrl = BASE_URL . '/purchase_orders.php';
$new   = bz_button('New purchase order', ['href' => $poUrl . '?new=1', 'icon' => 'plus', 'class' => 'flex-1 sm:flex-none']);
?>
<?= bz_page('Purchase orders', ['subtitle' => 'Order stock and receive it into inventory.']) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?php if (!$result['data']): ?>
  <?= bz_empty('No purchase orders yet.', $new) ?>
  <?php else: ?>
  <?= bz_toolbar('<p class="flex-1 text-base text-ink-2">' . number_format((int)$pg['total']) . ((int)$pg['total'] === 1 ? ' order' : ' orders') . '</p>', $new) ?>
  <?= bz_table_open(['PO', 'Supplier', ['Lines', 'right'], ['Subtotal', 'right'], 'Status', 'Created', '']) ?>
    <?php foreach ($result['data'] as $po): $href = $poUrl . '?id=' . (int)$po['id']; ?>
    <tr class="<?= bz_tr_class() ?> cursor-pointer" data-href="<?= e($href) ?>">
      <td class="<?= bz_td_class('', 'title') ?>">PO #<?= (int)$po['id'] ?></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($po['supplier_name']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= (int)$po['line_count'] ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money((int)$po['subtotal']) ?></td>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge(ucfirst($po['status']), $statusTone[$po['status']] ?? 'neutral') ?></td>
      <td class="<?= bz_td_class('muted') ?>"><?= e(date('j M Y', strtotime($po['created_at']))) ?></td>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_link('Open', $href),
          $po['status'] === 'draft' ? bz_menu_post('Mark as sent', $poUrl, ['action' => 'send', 'id' => (int)$po['id']]) : '',
      ]) ?></td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $poUrl, 'orders') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
