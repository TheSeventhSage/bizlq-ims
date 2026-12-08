<?php
// New sale: pick products, check the total, record it.
$cfg = [
    'search' => BASE_URL . '/sales.php?ajax=search', 'scan' => BASE_URL . '/sales.php?ajax=scan', 'serials' => BASE_URL . '/sales.php?ajax=serials',
    'tax' => $taxEnabled, 'uom' => $uomEnabled, 'vatInclusive' => $vatInclusive, 'cust' => $custEnabled,
    'key' => $cartKey, 'confirm' => !$skipPreview,
];
$field = bz_input_class();
$selectCls = ['class' => 'flex-1 sm:flex-none min-w-0'];
$link  = 'w-full inline-flex items-center min-h-[44px] text-base font-medium text-primary-strong hover:underline';
?>
<form method="POST" id="sale-form" action="<?= BASE_URL ?>/sales.php" data-sale='<?= e(json_encode($cfg)) ?>'
      class="flex flex-col lg:h-[calc(100dvh-7.6rem)] pb-24 lg:pb-0">
  <?= CSRF::field() ?>
  <input type="hidden" name="action" value="create_sale">
  <input type="hidden" name="idem_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
  <input type="hidden" name="hide_preview_again" id="hide-preview-again" value="">
  <div id="sale-lines-out" hidden></div>

  <div class="shrink-0"><?= bz_page('New sale', ['subtitle' => 'Add products, check the total, then record the sale.']) ?></div>

  <div class="flex-1 min-h-0 lg:grid lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-6">
    <section aria-label="Products" class="flex flex-col min-h-0 bg-surface border border-line rounded-2xl shadow-sm overflow-hidden">
      <div class="shrink-0 p-4 flex flex-wrap gap-3 border-b border-line [&>div]:basis-full sm:[&>div]:basis-0">
        <?= bz_search('sale-search', $scanEnabled ? 'Search or scan a product' : 'Search products', ['autofocus' => true]) ?>
        <?php if ($cats) echo bz_select('', [0 => 'All categories'] + array_column($cats, 'name', 'id'), 0, ['id' => 'sale-cat', 'aria-label' => 'Category'] + $selectCls); ?>
        <?php if ($locChoice) echo bz_select('location_id', array_column($saleLocs, 'name', 'id'), $mainLocId, ['id' => 'sale-location', 'aria-label' => 'Sell from'] + $selectCls); ?>
      </div>
      <div class="flex-1 min-h-0 overflow-y-auto">
        <?= bz_table_open(['Product', ['Stock', 'hide-sm'], ['Price', 'right hide-sm'], ''], ['id' => 'sale-list', 'sticky' => true, 'noStack' => true]) . bz_table_close() ?>
        <p id="sale-status" class="px-5 py-6 text-base text-ink-3" role="status" aria-live="polite"></p>
      </div>
    </section>

    <aside id="sale-cart" aria-label="Current sale"
           class="hidden lg:flex fixed lg:static inset-0 z-40 lg:z-auto flex-col min-h-0 bg-surface lg:border lg:border-line lg:rounded-2xl lg:shadow-sm lg:overflow-hidden">
      <div class="shrink-0 flex items-center gap-3 px-5 h-14 border-b border-line">
        <h2 class="text-base font-semibold text-ink">Current sale</h2>
        <span id="cart-count" class="text-sm text-ink-3"></span>
        <button type="button" data-cart-close class="lg:hidden ml-auto inline-flex items-center justify-center w-11 h-11 rounded-lg hover:bg-surface-2" aria-label="Close"><?= ui_icon('x', 'w-5 h-5', 1.8) ?></button>
      </div>

      <div class="flex-1 min-h-0 overflow-y-auto px-5">
        <p id="cart-empty" class="py-12 text-center text-base text-ink-3">No products added yet.</p>
        <ul id="cart-lines" class="divide-y divide-line"></ul>
        <div id="cart-extra" class="border-t border-line py-1" hidden>
          <div id="free-row" hidden><?= bz_check('free_items', 'Yes, give the ₦0 item for free') ?></div>
          <button type="button" data-toggle="cust-box" class="<?= $link ?>" id="cust-link">Add customer</button>
          <div id="cust-box" class="pb-3 space-y-3" hidden>
            <?php if ($crmOn): ?>
            <input type="tel" name="customer_phone" id="customer-phone" maxlength="30" autocomplete="off" placeholder="Phone" aria-label="Customer phone"
                   data-crm-lookup="<?= BASE_URL ?>/customer_lookup.php" data-crm-name="customer-name" data-crm-label="crm-label" class="<?= $field ?>">
            <input type="text" name="customer_name" id="customer-name" maxlength="160" placeholder="Name" aria-label="Customer name" class="<?= $field ?>">
            <p id="crm-label" class="text-sm text-ink-3"></p>
            <?php endif; ?>
            <?php if ($custEnabled): ?>
            <select name="customer_id" id="customer-id" aria-label="Account customer" class="<?= $field ?>">
              <option value="">Walk-in customer</option>
              <?php foreach ($customers as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
            </select>
            <?php if ($canAddCustomer): ?>
            <button type="button" data-toggle="new-cust" class="<?= $link ?>">New customer</button>
            <div id="new-cust" class="space-y-3" hidden data-new-customer="<?= BASE_URL ?>/customers.php">
              <input type="text" id="new-cust-name" maxlength="160" placeholder="Customer name" aria-label="New customer name" autocomplete="off" class="<?= $field ?>">
              <input type="tel" id="new-cust-phone" maxlength="60" placeholder="Phone (optional)" aria-label="New customer phone" autocomplete="off" class="<?= $field ?>">
              <button type="button" id="new-cust-save" class="<?= bz_button_class('secondary') ?> w-full">Save customer</button>
            </div>
            <?php endif; ?>
            <?= bz_check('payment_type', 'Sell on credit', ['id' => 'pay-credit', 'value' => 'credit']) ?>
            <input type="date" name="due_date" id="credit-due" min="<?= date('Y-m-d') ?>" aria-label="Due date" class="<?= $field ?>" hidden>
            <?php if (Permission::can('credit.override')): ?>
            <div id="override-row" hidden><?= bz_check('credit_override', 'Allow this sale to pass the credit limit') ?></div>
            <?php endif; ?>
            <?php endif; ?>
          </div>
          <button type="button" data-toggle="more-box" class="<?= $link ?>">Add note<?= $taxEnabled ? ' or discount' : '' ?></button>
          <div id="more-box" class="pb-3 space-y-3" hidden>
            <input type="text" name="notes" maxlength="500" placeholder="Note" aria-label="Note" class="<?= $field ?>">
            <?php if ($taxEnabled): ?>
            <input type="number" name="order_discount" id="order-discount" step="0.01" min="0" placeholder="Discount on the whole sale (₦)" aria-label="Discount on the whole sale" class="<?= $field ?>">
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="shrink-0 px-5 py-4 border-t border-line bg-surface">
        <dl id="cart-totals" class="space-y-1 text-base"></dl>
        <div class="mt-4"><?= bz_segmented('payment_method', ['cash' => 'Cash', 'pos' => 'POS', 'transfer' => 'Transfer', 'ussd' => 'USSD'], 'cash', 'Paid by') ?></div>
        <?= bz_button('Record sale', ['type' => 'submit', 'size' => 'lg', 'class' => 'mt-3 w-full', 'attrs' => 'id="sale-submit" disabled']) ?>
      </div>
    </aside>
  </div>

  <div id="sale-bar" class="lg:hidden fixed bottom-0 inset-x-0 z-30 p-3 bg-surface border-t border-line" hidden>
    <button type="button" data-cart-open class="w-full h-12 rounded-lg bg-primary text-primary-fg text-base font-semibold inline-flex items-center justify-between px-5">
      <span id="bar-count">0 items</span><span id="bar-total">₦0.00</span>
    </button>
  </div>

  <div id="sale-confirm" hidden class="ims-dlg-back">
    <div class="ims-dlg" role="dialog" aria-modal="true" aria-labelledby="sale-confirm-t">
      <h2 class="ims-dlg-title" id="sale-confirm-t">Confirm this sale</h2>
      <ul id="confirm-lines" class="mt-4 divide-y divide-line text-base"></ul>
      <div class="mt-3 pt-3 border-t border-line flex justify-between items-baseline">
        <span class="text-base text-ink">Total</span><span id="confirm-total" class="text-2xl font-bold text-ink tabular-nums"></span>
      </div>
      <p id="confirm-meta" class="mt-1 text-sm text-ink-3"></p>
      <label class="mt-4 flex items-center gap-3 min-h-[44px] text-sm text-ink-2"><input type="checkbox" id="confirm-skip" class="h-5 w-5 rounded border-line"> Don't ask again</label>
      <div class="ims-dlg-actions">
        <button type="button" data-confirm-cancel class="ims-dlg-btn">Back</button>
        <button type="button" data-confirm-ok class="ims-dlg-btn is-primary">Record sale</button>
      </div>
    </div>
  </div>
</form>
<?php if ($crmOn): ?><script src="<?= BASE_URL ?>/assets/js/crm_lookup.js" defer></script><?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/sale.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/js/sale.js') ?>" defer></script>
