<?php
$done    = $sale['status'] === 'completed';
$credit  = ($sale['payment_type'] ?? 'cash') === 'credit';
$hasTax  = (int)($sale['tax_total'] ?? 0) > 0;
$hasDisc = (int)($sale['discount_total'] ?? 0) > 0;
$when    = date('j M Y, g:i a', strtotime($sale['created_at'])) . ($sale['created_by_username'] ? ' · recorded by ' . $sale['created_by_username'] : '');
$headers = ['Product', ['Qty', 'right'], ['Price', 'right'], ['Total', 'right']];
if ($canMoney) { $headers[] = ['Cost', 'right']; $headers[] = ['Profit', 'right']; }
$span    = $canMoney ? '<td colspan="2"></td>' : '';
$row     = 'px-4 sm:px-5 py-2.5';

ob_start();
echo bz_button('Print receipt', ['href' => BASE_URL . '/sales.php?action=receipt&id=' . (int)$sale['id'], 'variant' => 'secondary', 'attrs' => 'target="_blank" rel="noopener"', 'class' => 'flex-1 sm:flex-none']);
if ($canVoid): ?>
<form method="POST" data-confirm="Void this sale? Stock will be put back." data-confirm-tone="danger" class="flex-1 sm:flex-none flex">
  <?= CSRF::field() ?>
  <input type="hidden" name="action" value="void">
  <input type="hidden" name="sale_id" value="<?= (int)$sale['id'] ?>">
  <?= bz_button('Void sale', ['type' => 'submit', 'variant' => 'secondary', 'class' => 'flex-1 text-danger-fg']) ?>
</form>
<?php elseif ($canRefund):
    echo bz_button('Refund items', ['href' => BASE_URL . '/returns.php?action=new&sale_id=' . (int)$sale['id'], 'variant' => 'secondary', 'class' => 'flex-1 sm:flex-none']);
endif;
$actions = ob_get_clean();
?>
<?= bz_page('Sale #' . (int)$sale['id'], ['subtitle' => $when, 'back' => $back, 'actions' => $actions]) ?>

<div class="grid grid-cols-1 2xl:grid-cols-3 gap-5 items-start">
  <?= bz_card_open(['title' => 'Items', 'pad' => false, 'class' => '2xl:col-span-2 overflow-hidden']) ?>
    <?= bz_table_open($headers) ?>
      <?php foreach ($items as $item): ?>
      <tr>
        <td class="<?= bz_td_class('', 'title') ?>"><?= e($item['product_name']) ?><?php if (!empty($serials[(int)$item['id']])): ?><span class="block mt-1 text-sm font-normal font-mono text-ink-3 [overflow-wrap:anywhere]">S/N: <?= e(implode(', ', $serials[(int)$item['id']])) ?></span><?php endif; ?></td>
        <td class="<?= bz_td_class('right', 'sub') ?> text-ink-2">
          <?php if (!empty($item['uom_id']) && $item['uom_quantity'] !== null): ?>
            <?= fmt_qty($item['uom_quantity']) ?> × <?= rtrim(rtrim(number_format((float)$item['uom_factor'], 2), '0'), '.') ?> = <?= fmt_qty($item['quantity']) ?>
          <?php else: ?><?= fmt_qty($item['quantity']) ?><?php endif; ?>
          <?= e($item['unit']) ?>
        </td>
        <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money($item['unit_price']) ?></td>
        <td class="<?= bz_td_class('right', 'value') ?> text-ink"><?= money($item['line_revenue']) ?></td>
        <?php if ($canMoney): ?>
        <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money($item['line_cogs']) ?></td>
        <td class="<?= bz_td_class('right') ?> <?= bz_sign_class((float)$item['line_gross_profit']) ?>"><?= money($item['line_gross_profit']) ?></td>
        <?php endif; ?>
      </tr>
      <?php endforeach; ?>
    <?php ob_start(); ?>
      <tr class="font-semibold text-ink">
        <td colspan="3" class="<?= $row ?>"><?= $hasTax || $hasDisc ? 'Net of tax' : 'Total' ?></td>
        <td class="<?= $row ?> text-right tabular-nums"><?= money($sale['revenue']) ?></td>
        <?php if ($canMoney): ?>
        <td class="<?= $row ?> text-right tabular-nums"><?= money($sale['cogs']) ?></td>
        <td class="<?= $row ?> text-right tabular-nums <?= bz_sign_class((float)$sale['gross_profit']) ?>"><?= money($sale['gross_profit']) ?></td>
        <?php endif; ?>
      </tr>
      <?php if ($hasDisc): ?>
      <tr class="text-ink-2"><td colspan="3" class="<?= $row ?>">Discount given</td><td class="<?= $row ?> text-right tabular-nums">−<?= money($sale['discount_total']) ?></td><?= $span ?></tr>
      <?php endif; ?>
      <?php if ($hasTax): ?>
      <tr class="text-ink-2"><td colspan="3" class="<?= $row ?>">Tax</td><td class="<?= $row ?> text-right tabular-nums"><?= money($sale['tax_total']) ?></td><?= $span ?></tr>
      <tr class="font-semibold text-ink border-t border-line"><td colspan="3" class="<?= $row ?>">Total charged</td><td class="<?= $row ?> text-right tabular-nums"><?= money($sale['gross_total']) ?></td><?= $span ?></tr>
      <?php endif; ?>
    <?= bz_table_close(ob_get_clean()) ?>
  <?= bz_card_close() ?>

  <div class="space-y-5">
    <?= bz_card_open(['title' => 'Details']) ?>
      <dl class="space-y-3 text-base">
        <div class="flex justify-between gap-4"><dt class="text-ink-3">Status</dt><dd><?= bz_badge($done ? 'Completed' : 'Voided', $done ? 'success' : 'danger') ?></dd></div>
        <div class="flex justify-between gap-4"><dt class="text-ink-3">Payment</dt><dd class="text-ink"><?= e($payLabel) ?></dd></div>
        <div class="flex justify-between gap-4"><dt class="text-ink-3">Customer</dt>
          <dd class="text-ink text-right"><?php if ($saleCustomer): ?><a href="<?= BASE_URL ?>/customers.php?action=view&amp;id=<?= (int)$saleCustomer['id'] ?>" class="font-semibold text-primary-strong hover:underline"><?= e($saleCustomer['name']) ?></a><?php else: ?><?= e($sale['customer_name'] ?: 'Walk-in') ?><?php endif; ?></dd></div>
        <?php if ($saleInvoice): ?>
        <div class="flex justify-between gap-4"><dt class="text-ink-3">Invoice</dt><dd><a href="<?= BASE_URL ?>/invoices.php?action=view&amp;id=<?= (int)$saleInvoice['id'] ?>" class="font-semibold text-primary-strong hover:underline"><?= e($saleInvoice['invoice_number']) ?></a></dd></div>
        <?php endif; ?>
        <?php foreach ($summary as $g): ?>
        <div class="flex justify-between gap-4"><dt class="text-ink-3"><?= e($g['category']) ?></dt><dd class="text-ink text-right"><?= e(implode(', ', $g['products'])) ?></dd></div>
        <?php endforeach; ?>
      </dl>
    <?= bz_card_close() ?>

    <?= bz_card_open(['title' => 'Notes']) ?>
      <?php if (!empty($sale['notes'])): ?>
      <p class="mb-4 text-base text-ink-2 whitespace-pre-line"><?= e($sale['notes']) ?></p>
      <?php endif; ?>
      <form method="POST" class="space-y-3">
        <?= CSRF::field() ?>
        <input type="hidden" name="action" value="save_note">
        <input type="hidden" name="sale_id" value="<?= (int)$sale['id'] ?>">
        <textarea name="note" rows="2" maxlength="500" placeholder="Add a note" aria-label="Add a note" class="<?= bz_input_class() ?> h-auto py-2.5"></textarea>
        <?= bz_button('Add note', ['type' => 'submit', 'variant' => 'secondary']) ?>
      </form>
    <?= bz_card_close() ?>
  </div>
</div>
