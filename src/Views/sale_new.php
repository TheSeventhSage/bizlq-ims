<?php
// New sale: pick products, check the total, record it.
$cfg = [
    'search' => BASE_URL . '/sales.php?ajax=search', 'scan' => $scanEnabled ? BASE_URL . '/sales.php?ajax=scan' : null,
    'tax' => $taxEnabled, 'uom' => $uomEnabled, 'vatInclusive' => $vatInclusive, 'cust' => $custEnabled,
    'key' => 'ims-sale-' . (int)Tenant::id() . '-' . (int)($_SESSION['user_id'] ?? 0), 'confirm' => !$skipPreview,
];
$field = 'w-full h-11 px-3.5 rounded-lg border border-line bg-surface text-base text-ink placeholder:text-ink-3 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
$link  = 'w-full inline-flex items-center min-h-[44px] text-base font-medium text-primary-strong hover:underline';
?>
<form method="POST" id="sale-form" action="<?= BASE_URL ?>/sales.php" data-sale='<?= e(json_encode($cfg)) ?>'
      class="flex flex-col lg:h-[calc(100dvh-7.6rem)] pb-24 lg:pb-0">
  <?= CSRF::field() ?>
  <input type="hidden" name="action" value="create_sale">
  <input type="hidden" name="idem_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
  <input type="hidden" name="hide_preview_again" id="hide-preview-again" value="">
  <div id="sale-lines-out" hidden></div>

  <div class="shrink-0 mb-5">
    <h1 class="text-2xl font-bold tracking-tight text-ink">New sale</h1>
    <p class="mt-1 text-base text-ink-3">Add products, check the total, then record the sale.</p>
  </div>

  <div class="flex-1 min-h-0 lg:grid lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-6">
    <section aria-label="Products" class="flex flex-col min-h-0 bg-surface border border-line rounded-lg shadow-sm">
      <div class="shrink-0 p-4 flex flex-wrap gap-3 border-b border-line">
        <div class="relative flex-1 min-w-[12rem]">
          <span class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-ink-3"><?= ui_icon('search', 'w-5 h-5', 1.8) ?></span>
          <input id="sale-search" type="search" autocomplete="off" autofocus enterkeyhint="search"
                 placeholder="<?= $scanEnabled ? 'Search or scan a product' : 'Search products' ?>" aria-label="Search products" class="<?= $field ?> pl-11">
        </div>
        <?php if ($cats): ?>
        <select id="sale-cat" aria-label="Category" class="h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink">
          <option value="0">All categories</option>
          <?php foreach ($cats as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
        </select>
        <?php endif; ?>
        <?php if ($locChoice): ?>
        <select name="location_id" id="sale-location" aria-label="Sell from" class="h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink">
          <?php foreach ($saleLocs as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (int)$l['id'] === $mainLocId ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
        </select>
        <?php endif; ?>
      </div>
      <div class="flex-1 min-h-0 overflow-y-auto">
        <table class="w-full text-base" data-no-stack>
          <thead class="sticky top-0 bg-surface-2 text-left text-sm text-ink-3">
            <tr>
              <th class="px-4 py-2.5 font-medium">Product</th>
              <th class="px-4 py-2.5 font-medium hidden sm:table-cell">Stock</th>
              <th class="px-4 py-2.5 font-medium text-right">Price</th>
              <th class="px-4 py-2.5 w-28"><span class="sr-only">Add</span></th>
            </tr>
          </thead>
          <tbody id="sale-list" class="divide-y divide-line"></tbody>
        </table>
        <p id="sale-status" class="px-4 py-6 text-base text-ink-3" role="status" aria-live="polite"></p>
      </div>
    </section>

    <aside id="sale-cart" aria-label="Current sale"
           class="hidden lg:flex fixed lg:static inset-0 z-40 lg:z-auto flex-col min-h-0 bg-surface lg:border lg:border-line lg:rounded-lg lg:shadow-sm">
      <div class="shrink-0 flex items-center gap-3 px-5 h-14 border-b border-line">
        <h2 class="text-base font-semibold text-ink">Current sale</h2>
        <span id="cart-count" class="text-sm text-ink-3"></span>
        <button type="button" data-cart-close class="lg:hidden ml-auto inline-flex items-center justify-center w-11 h-11 rounded-lg hover:bg-surface-2" aria-label="Close"><?= ui_icon('x', 'w-5 h-5', 1.8) ?></button>
      </div>

      <div class="flex-1 min-h-0 overflow-y-auto px-5">
        <p id="cart-empty" class="py-12 text-center text-base text-ink-3">No products added yet.</p>
        <ul id="cart-lines" class="divide-y divide-line"></ul>
        <div id="cart-extra" class="border-t border-line py-1" hidden>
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
            <label class="flex items-center gap-3 min-h-[44px] text-base text-ink"><input type="checkbox" id="pay-credit" name="payment_type" value="credit" class="h-5 w-5 rounded border-line"> Sell on credit</label>
            <input type="date" name="due_date" id="credit-due" min="<?= date('Y-m-d') ?>" aria-label="Due date" class="<?= $field ?>" hidden>
            <?php endif; ?>
          </div>
          <button type="button" data-toggle="more-box" class="<?= $link ?>">Add note<?= $taxEnabled ? ' or discount' : '' ?></button>
          <div id="more-box" class="pb-3 space-y-3" hidden>
            <input type="text" name="notes" maxlength="500" placeholder="Note" aria-label="Note" class="<?= $field ?>">
            <?php if ($taxEnabled): ?>
            <input type="number" name="order_discount" id="order-discount" step="0.01" min="0" placeholder="Discount on the whole sale (₦)" aria-label="Discount on the whole sale" class="<?= $field ?>">
            <?php endif; ?>
            <label class="flex items-center gap-3 min-h-[44px] text-base text-ink"><input type="checkbox" name="free_items" value="1" class="h-5 w-5 rounded border-line"> Includes a free item</label>
            <?php if (Permission::can('credit.override')): ?>
            <label class="flex items-center gap-3 min-h-[44px] text-base text-ink"><input type="checkbox" name="credit_override" value="1" class="h-5 w-5 rounded border-line"> Allow over the credit limit</label>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <div class="shrink-0 px-5 py-4 border-t border-line bg-surface lg:rounded-b-lg">
        <dl id="cart-totals" class="space-y-1 text-base"></dl>
        <fieldset class="mt-4">
          <legend class="sr-only">Paid by</legend>
          <div class="grid grid-cols-4 rounded-lg border border-line overflow-hidden divide-x divide-line">
            <?php foreach (['cash' => 'Cash', 'pos' => 'POS', 'transfer' => 'Transfer', 'ussd' => 'USSD'] as $val => $lbl): ?>
            <label class="relative">
              <input type="radio" name="payment_method" value="<?= $val ?>" <?= $val === 'cash' ? 'checked' : '' ?> class="peer sr-only">
              <span class="flex items-center justify-center h-11 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-primary-soft peer-checked:text-primary-strong peer-checked:font-semibold peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary"><?= $lbl ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <button type="submit" id="sale-submit" disabled
                class="mt-3 w-full h-12 rounded-lg bg-primary text-primary-fg text-base font-semibold hover:bg-primary-strong disabled:bg-surface-3 disabled:text-ink-3 disabled:cursor-not-allowed inline-flex items-center justify-center">
          Record sale
        </button>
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
