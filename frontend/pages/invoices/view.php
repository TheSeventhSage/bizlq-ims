<?php
// One invoice: items, payments and a record-payment sheet.
/** @var array $inv */
/** @var array $lines */
/** @var array $payments */
/** @var int $outstanding */
/** @var bool $canPay */
$tone     = ['unpaid' => 'warning', 'partial' => 'info', 'paid' => 'success'];
$custLink = '<a href="' . BASE_URL . '/customers.php?action=view&amp;id=' . (int)$inv['customer_id'] . '" class="font-semibold text-primary-strong hover:underline">' . e($inv['customer_name']) . '</a>';
ob_start();
echo bz_button('Print / PDF', ['href' => BASE_URL . '/invoice_print.php?id=' . (int)$inv['id'], 'variant' => 'secondary', 'attrs' => 'target="_blank" rel="noopener"', 'class' => 'flex-1 sm:flex-none']);
if ($canPay) echo bz_button('Record payment', ['attrs' => bz_sheet_trigger('inv-pay'), 'class' => 'flex-1 sm:flex-none']);
$actions = ob_get_clean();
?>
<?= bz_page($inv['invoice_number'], ['subtitle' => date('j M Y', strtotime($inv['invoice_date'])) . ($inv['due_date'] ? ' · due ' . date('j M Y', strtotime($inv['due_date'])) : ''), 'back' => [BASE_URL . '/invoices.php', 'Back to Invoices'], 'actions' => $actions]) ?>

<div class="grid grid-cols-1 xl:grid-cols-3 gap-5 items-start">
  <div class="space-y-5 xl:col-span-2">
    <?php if ($lines): ?>
    <?= bz_card_open(['title' => 'Items', 'pad' => false, 'class' => 'overflow-hidden']) ?>
      <?= bz_table_open(['Item', ['Qty', 'right'], ['Unit price', 'right'], ['Amount', 'right']]) ?>
        <?php foreach ($lines as $l): ?>
        <tr>
          <td class="<?= bz_td_class('', 'title') ?>"><?= e($l['product_name']) ?></td>
          <td class="<?= bz_td_class('right') ?> text-ink-2"><?= fmt_qty($l['quantity']) ?></td>
          <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money($l['unit_price']) ?></td>
          <td class="<?= bz_td_class('right') ?> font-medium text-ink"><?= money($l['line_revenue']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
    <?= bz_card_close() ?>
    <?php endif; ?>

    <?= bz_card_open(['title' => 'Payment history', 'pad' => false, 'class' => 'overflow-hidden']) ?>
      <?php if (!$payments): ?>
      <?= bz_empty('No payments recorded.') ?>
      <?php else: ?>
      <?= bz_table_open(['Date', 'Method', ['Amount', 'right']]) ?>
        <?php foreach ($payments as $p): ?>
        <tr class="<?= bz_tr_class() ?>">
          <td class="<?= bz_td_class('', 'title') ?>"><?= date('j M Y', strtotime($p['paid_on'])) ?></td>
          <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e(ucfirst((string)$p['method'])) ?><?= $p['reference'] ? ' · ' . e($p['reference']) : '' ?></td>
          <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-success-fg"><?= money($p['amount']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
      <?php endif; ?>
    <?= bz_card_close() ?>
  </div>

  <div class="space-y-5">
    <?= bz_card_open(['title' => 'Amounts']) ?>
      <?= bz_kv([
          ['Total', '<span class="tabular-nums">' . (money($inv['total'])) . '</span>'],
          ['Paid', '<span class="tabular-nums text-success-fg">' . (money($inv['amount_paid'])) . '</span>'],
          ['Outstanding', '<span class="font-semibold tabular-nums ' . ($outstanding > 0 ? 'text-danger-fg' : 'text-ink') . '">' . (money($outstanding)) . '</span>'],
      ]) ?>
    <?= bz_card_close() ?>

    <?= bz_card_open(['title' => 'Details']) ?>
      <?= bz_kv([
          ['Status', bz_badge(ucfirst((string)$inv['status']), $tone[$inv['status']] ?? 'neutral')],
          ['Customer', $custLink],
          ['Invoice date', e(date('j M Y', strtotime($inv['invoice_date'])))],
          ['Due date', $inv['due_date'] ? e(date('j M Y', strtotime($inv['due_date']))) : ''],
      ]) ?>
    <?= bz_card_close() ?>
  </div>
</div>

<?php if ($canPay): ?>
<?= bz_sheet_open('inv-pay', 'Record payment') ?>
  <form method="POST" id="inv-pay-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="payment"><input type="hidden" name="invoice_id" value="<?= (int)$inv['id'] ?>">
    <?= bz_field('Amount', bz_input('amount', ['id' => 'inv-amount', 'type' => 'number', 'step' => '0.01', 'min' => '0.01', 'max' => Money::input($outstanding), 'value' => Money::input($outstanding), 'required' => true, 'inputmode' => 'decimal', 'class' => 'text-right tabular-nums']), ['for' => 'inv-amount']) ?>
    <?= bz_field('Method', bz_select('method', ['cash' => 'Cash', 'transfer' => 'Transfer', 'card' => 'Card', 'other' => 'Other'], 'cash', ['id' => 'inv-method']), ['for' => 'inv-method']) ?>
    <?= bz_field('Date', bz_input('paid_on', ['id' => 'inv-date', 'type' => 'date', 'value' => date('Y-m-d'), 'max' => date('Y-m-d')]), ['for' => 'inv-date']) ?>
    <?= bz_field('Reference', bz_input('reference', ['id' => 'inv-ref', 'maxlength' => '120', 'placeholder' => 'Optional']), ['for' => 'inv-ref']) ?>
  </form>
<?= bz_sheet_close(bz_button('Save payment', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="inv-pay-f"'])) ?>
<?php endif; ?>
