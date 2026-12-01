<?php
// Online orders: order page status, waiting orders, recently handled.
$tip = bz_tip('Customers open this link, choose what they want and send you an order request. Nothing is paid on the page. You confirm each order here, and it becomes a sale.', 'Your order page');
$settingsBtn = $canSet
    ? bz_button('Order page settings', ['variant' => $enabled ? 'secondary' : 'primary', 'attrs' => bz_sheet_trigger('ord-settings'), 'class' => 'flex-1 sm:flex-none'])
    : '';
?>
<?= bz_page('Online orders', ['subtitle' => 'Requests from your order page.', 'actions' => $settingsBtn]) ?>
<div class="max-w-4xl space-y-5">

  <?= bz_card_open(['title' => 'Your order page', 'action' => $tip . bz_badge($enabled ? 'On' : 'Off', $enabled ? 'success' : 'neutral')]) ?>
    <?php if ($enabled): ?>
    <p class="text-base text-ink-2">Share this link: <a class="font-semibold text-primary-strong hover:underline break-all" href="<?= e($link) ?>" target="_blank" rel="noopener"><?= e($link) ?></a></p>
    <?php else: ?>
    <p class="text-base text-ink-2">Your order page is off. Customers cannot send orders.</p>
    <?php endif; ?>
  <?= bz_card_close() ?>

  <div>
    <h2 class="mb-3 text-base font-semibold text-ink">Waiting for you (<?= count($lists['waiting']) ?>)</h2>
    <?php if (!$lists['waiting']): ?>
    <?= bz_card_open(['pad' => false]) ?><?= bz_empty('No orders waiting.') ?><?= bz_card_close() ?>
    <?php endif; ?>
    <div class="space-y-4">
      <?php foreach ($lists['waiting'] as $o):
          $rows = [];
          foreach ($o['lines'] as $l) $rows[] = [$l['product_name'] . ' × ' . $qty($l['quantity']), '<span class="tabular-nums">' . (money((int)$l['line_total_kobo'])) . '</span>'];
      ?>
      <?= bz_card_open() ?>
        <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
          <div class="min-w-0">
            <p class="text-base font-semibold text-ink"><?= e($o['customer_name']) ?> <span class="font-normal text-ink-2"><?= e($o['customer_phone']) ?></span></p>
            <p class="text-sm text-ink-3">Order <span class="font-semibold"><?= e($o['ref']) ?></span> · <?= e(date('j M Y, H:i', strtotime($o['created_at']))) ?></p>
          </div>
          <p class="text-base font-bold text-ink tabular-nums"><?= money((int)$o['total_kobo']) ?></p>
        </div>
        <div class="mt-2"><?= bz_kv($rows) ?></div>
        <?php if (!empty($o['note'])): ?><p class="mt-3 text-base text-ink-2"><span class="font-semibold">Note:</span> <?= e($o['note']) ?></p><?php endif; ?>
        <div class="mt-4 flex flex-wrap gap-3">
          <?php if ($canConfirm ?? true): ?>
          <form method="POST" data-confirm="Record this order as a sale now? Stock will be reduced." data-confirm-ok="Confirm as sale" class="w-full sm:w-auto flex">
            <?= CSRF::field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
            <?= bz_button('Confirm as sale', ['type' => 'submit', 'size' => 'lg', 'class' => 'flex-1']) ?>
          </form>
          <?php endif; ?>
          <?= bz_button('Call', ['href' => 'tel:' . $o['customer_phone'], 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']) ?>
          <form method="POST" data-confirm="Cancel this order?" data-confirm-ok="Cancel order" data-confirm-tone="danger" class="flex-1 sm:flex-none flex">
            <?= CSRF::field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
            <?= bz_button('Cancel order', ['type' => 'submit', 'variant' => 'secondary', 'class' => 'flex-1 text-danger-fg']) ?>
          </form>
        </div>
      <?= bz_card_close() ?>
      <?php endforeach; ?>
    </div>
  </div>

  <?php if ($lists['done']): ?>
  <?= bz_card_open(['title' => 'Handled recently', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?= bz_table_open(['Order', 'Customer', ['Total', 'right'], 'Result']) ?>
      <?php foreach ($lists['done'] as $o): $sold = $o['status'] === 'confirmed' && $o['sale_id']; $href = BASE_URL . '/sales.php?action=view&id=' . (int)$o['sale_id']; ?>
      <tr class="<?= bz_tr_class() ?>"<?= $sold ? ' data-href="' . e($href) . '"' : '' ?>>
        <td class="<?= bz_td_class('', 'title') ?>"><?= e($o['ref']) ?></td>
        <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($o['customer_name']) ?></td>
        <td class="<?= bz_td_class('right', 'value') ?>"><?= money((int)$o['total_kobo']) ?></td>
        <td class="<?= bz_td_class('', 'state') ?>">
          <?php if ($sold): ?><a class="text-base font-semibold text-primary-strong hover:underline" href="<?= e($href) ?>">Sale #<?= (int)$o['sale_id'] ?></a>
          <?php else: ?><?= bz_badge('Cancelled') ?><?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
  <?= bz_card_close() ?>
  <?php endif; ?>
</div>

<?php if ($canSet): ?>
<?= bz_sheet_open('ord-settings', 'Order page settings') ?>
  <form method="POST" id="ord-settings-f" class="space-y-5">
    <?= CSRF::field() ?>
    <input type="hidden" name="action" value="settings">
    <?= bz_toggle('orders_enabled', 'Take orders on my order page', ['checked' => (int)$t['orders_enabled'] === 1]) ?>
    <?= bz_field('Address name', bz_input('order_slug', ['id' => 'order_slug', 'maxlength' => 40, 'value' => $suggest, 'placeholder' => 'mama-chidi-store']), ['for' => 'order_slug', 'hint' => '3 to 40 letters, numbers or hyphens.']) ?>
    <?= bz_field('Message at the top (optional)', bz_input('order_intro', ['id' => 'order_intro', 'maxlength' => 300, 'value' => (string)($t['order_intro'] ?? ''), 'placeholder' => 'Open 8am to 8pm. Delivery within Aba.']), ['for' => 'order_intro']) ?>
  </form>
<?= bz_sheet_close(bz_button('Save', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="ord-settings-f"'])) ?>
<?php endif; ?>
