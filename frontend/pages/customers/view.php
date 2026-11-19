<?php
// One customer: balance figures, invoices and a record-payment sheet.
$contact = trim(($customer['email'] ?? '') . (($customer['email'] ?? '') && ($customer['phone'] ?? '') ? ' · ' : '') . ($customer['phone'] ?? ''));
$tone    = ['unpaid' => ['Unpaid', 'warning'], 'partial' => ['Partial', 'info'], 'paid' => ['Paid', 'success'], 'void' => ['Void', 'neutral']];
$badge   = function (string $s) use ($tone): string { [$l, $t] = $tone[$s] ?? [ucfirst($s), 'neutral']; return bz_badge($l, $t); };
$day     = fn($d): string => $d ? date('j M Y', strtotime((string)$d)) : '-';
$pay     = $hasOpen ? bz_button('Record payment', ['attrs' => bz_sheet_trigger('cust-pay'), 'class' => 'flex-1 sm:flex-none']) : '';
?>
<?= bz_page($customer['name'], ['subtitle' => $contact, 'back' => [BASE_URL . '/customers.php', 'Customers'], 'actions' => $pay]) ?>
<div class="max-w-4xl space-y-5">
  <div class="grid grid-cols-2 sm:grid-cols-3 gap-4">
    <?= bz_stat(['title' => 'Outstanding balance', 'value' => '<span class="' . ($balance > 0 ? 'text-danger-fg' : 'text-ink') . '">' . (money($balance)) . '</span>']) ?>
    <?= bz_stat(['title' => 'Credit limit', 'value' => (float)$customer['credit_limit'] > 0 ? (money($customer['credit_limit'])) : '-']) ?>
    <?= bz_stat(['title' => 'Invoices', 'value' => (string)count($invoices)]) ?>
  </div>

  <?= bz_card_open(['title' => 'Invoices', 'pad' => false, 'class' => 'overflow-hidden']) ?>
    <?php if (!$invoices): ?>
    <?= bz_empty('No invoices yet.') ?>
    <?php else: ?>
    <?= bz_table_open(['Invoice', 'Date', 'Due', ['Total', 'right'], ['Outstanding', 'right'], 'Status']) ?>
      <?php foreach ($invoices as $i): $href = BASE_URL . '/invoices.php?action=view&id=' . (int)$i['id']; ?>
      <tr class="<?= bz_tr_class() ?><?= $i['status'] === 'void' ? ' opacity-60' : '' ?>" data-href="<?= e($href) ?>">
        <td class="<?= bz_td_class('', 'title') ?>"><a href="<?= e($href) ?>" class="text-primary-strong hover:underline"><?= e($i['invoice_number']) ?></a></td>
        <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($day($i['invoice_date'])) ?></td>
        <td class="<?= bz_td_class('muted') ?>"><?= e($day($i['due_date'] ?? null)) ?></td>
        <td class="<?= bz_td_class('right') ?>"><?= money($i['total']) ?></td>
        <td class="<?= bz_td_class('right', 'value') ?> font-semibold"><?= money($i['outstanding']) ?></td>
        <td class="<?= bz_td_class('', 'state') ?>"><?= $badge((string)$i['status']) ?></td>
      </tr>
      <?php endforeach; ?>
    <?= bz_table_close() ?>
    <?php endif; ?>
  <?= bz_card_close() ?>
</div>

<?php if ($hasOpen): ?>
<?= bz_sheet_open('cust-pay', 'Record a payment') ?>
  <form method="POST" id="cust-pay-f" class="space-y-4">
    <?= CSRF::field() ?><input type="hidden" name="action" value="payment"><input type="hidden" name="customer_id" value="<?= (int)$customer['id'] ?>">
    <?= bz_field('Amount (₦)', bz_input('amount', ['id' => 'pay_amount', 'type' => 'number', 'step' => '0.01', 'min' => '0.01', 'max' => Money::input($balance), 'required' => true, 'inputmode' => 'decimal', 'class' => 'text-right']), ['for' => 'pay_amount', 'hint' => 'Applied to the oldest invoices first.']) ?>
    <div class="grid gap-4 sm:grid-cols-2">
      <?= bz_field('Method', bz_select('method', ['cash' => 'Cash', 'transfer' => 'Transfer', 'card' => 'Card', 'other' => 'Other'], 'cash', ['id' => 'pay_method']), ['for' => 'pay_method']) ?>
      <?= bz_field('Date', bz_input('paid_on', ['id' => 'pay_date', 'type' => 'date', 'value' => date('Y-m-d'), 'max' => date('Y-m-d')]), ['for' => 'pay_date']) ?>
    </div>
    <?= bz_field('Reference (optional)', bz_input('reference', ['id' => 'pay_ref', 'maxlength' => 120]), ['for' => 'pay_ref']) ?>
  </form>
<?= bz_sheet_close(bz_button('Record payment', ['type' => 'submit', 'size' => 'lg', 'attrs' => 'form="cust-pay-f"'])) ?>
<?php endif; ?>
