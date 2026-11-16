<?php
// New sale: find products, review the sale, record it.
$cfg = [
    'search' => BASE_URL . '/sales.php?ajax=search', 'scan' => $scanEnabled ? BASE_URL . '/sales.php?ajax=scan' : null,
    'tax' => $taxEnabled, 'uom' => $uomEnabled, 'vatInclusive' => $vatInclusive, 'cust' => $custEnabled,
    'key' => 'ims-sale-' . (int)Tenant::id() . '-' . (int)($_SESSION['user_id'] ?? 0),
];
$field = 'w-full h-12 px-3.5 rounded-lg border border-line bg-surface text-base text-ink placeholder:text-ink-3 focus:border-ink focus:outline-none focus:ring-2 focus:ring-ink/10';
$link  = 'inline-flex items-center min-h-[44px] text-base font-medium text-ink-2 hover:text-ink';
?>
<form method="POST" id="sale-form" action="<?= BASE_URL ?>/sales.php" class="max-w-6xl mx-auto lg:grid lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-10 lg:items-start pb-24 lg:pb-0" data-sale='<?= e(json_encode($cfg)) ?>'>
  <?= CSRF::field() ?>
  <input type="hidden" name="action" value="create_sale">
  <input type="hidden" name="idem_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
  <div id="sale-lines-out" hidden></div>

  <section aria-label="Products" class="min-w-0">
    <div class="flex items-center gap-4 mb-6">
      <h1 class="text-2xl font-bold tracking-tight text-ink">New sale</h1>
      <?php if ($locChoice): ?>
      <label class="ml-auto flex items-center gap-2 text-base text-ink-2">From
        <select name="location_id" id="sale-location" class="h-11 px-3 rounded-lg border border-line bg-surface text-base text-ink">
          <?php foreach ($saleLocs as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (int)$l['id'] === $mainLocId ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <?php endif; ?>
    </div>

    <div class="relative">
      <span class="pointer-events-none absolute left-3.5 top-1/2 -translate-y-1/2 text-ink-3"><?= ui_icon('search', 'w-5 h-5', 1.8) ?></span>
      <input id="sale-search" type="search" autocomplete="off" autofocus enterkeyhint="search"
             placeholder="<?= $scanEnabled ? 'Search or scan' : 'Search products' ?>" aria-label="Search products" class="<?= $field ?> pl-11">
    </div>

    <?php if ($cats): ?>
    <nav id="sale-cats" class="mt-4 flex gap-6 overflow-x-auto border-b border-line" aria-label="Categories">
      <button type="button" data-cat="0" aria-pressed="true" class="shrink-0 h-11 -mb-px border-b-2 border-ink text-base font-medium text-ink">All</button>
      <?php foreach ($cats as $c): ?>
      <button type="button" data-cat="<?= (int)$c['id'] ?>" aria-pressed="false" class="shrink-0 h-11 -mb-px border-b-2 border-transparent text-base font-medium text-ink-3 hover:text-ink"><?= e($c['name']) ?></button>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <p id="sale-status" class="mt-4 text-sm text-ink-3" role="status" aria-live="polite"></p>
    <ul id="sale-list" class="mt-1 divide-y divide-line"></ul>
  </section>

  <aside id="sale-cart" aria-label="Current sale" class="hidden lg:block fixed lg:sticky inset-0 lg:inset-auto lg:top-6 z-40 lg:z-auto bg-surface lg:bg-transparent overflow-y-auto lg:overflow-visible">
    <div class="min-h-full lg:min-h-0 flex flex-col p-5 lg:p-0">
      <div class="flex items-center mb-2 lg:min-h-[44px]">
        <h2 class="text-base font-semibold text-ink">Current sale</h2>
        <button type="button" data-cart-close class="lg:hidden ml-auto inline-flex items-center justify-center w-11 h-11 rounded-lg hover:bg-surface-2" aria-label="Close"><?= ui_icon('x', 'w-5 h-5', 1.8) ?></button>
      </div>

      <p id="cart-empty" class="py-12 text-base text-ink-3 border-t border-line">No items yet.</p>
      <ul id="cart-lines" class="border-t border-line divide-y divide-line"></ul>

      <div id="cart-extra" class="mt-2 border-t border-line pt-2" hidden>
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
        <button type="button" data-toggle="more-box" class="<?= $link ?> block">Add note<?= $taxEnabled ? ' or discount' : '' ?></button>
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

      <div class="mt-auto lg:mt-4 pt-4 border-t border-line sticky bottom-0 bg-surface lg:bg-canvas pb-1">
        <dl id="cart-totals" class="space-y-1 text-base"></dl>
        <fieldset class="mt-4">
          <legend class="sr-only">Paid by</legend>
          <div class="grid grid-cols-4 rounded-lg border border-line overflow-hidden divide-x divide-line">
            <?php foreach (['cash' => 'Cash', 'pos' => 'POS', 'transfer' => 'Transfer', 'ussd' => 'USSD'] as $val => $lbl): ?>
            <label class="relative">
              <input type="radio" name="payment_method" value="<?= $val ?>" <?= $val === 'cash' ? 'checked' : '' ?> class="peer sr-only">
              <span class="flex items-center justify-center h-12 text-sm font-medium text-ink-2 cursor-pointer bg-surface hover:bg-surface-2 peer-checked:bg-ink peer-checked:text-surface peer-focus-visible:ring-2 peer-focus-visible:ring-inset peer-focus-visible:ring-primary"><?= $lbl ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
        <button type="submit" id="sale-submit" disabled
                class="mt-3 w-full h-14 rounded-lg bg-primary text-primary-fg text-base font-semibold hover:bg-primary-strong disabled:bg-surface-3 disabled:text-ink-3 disabled:cursor-not-allowed inline-flex items-center justify-center">
          Record sale
        </button>
      </div>
    </div>
  </aside>

  <div id="sale-bar" class="lg:hidden fixed bottom-0 inset-x-0 z-30 p-3 bg-surface border-t border-line" hidden>
    <button type="button" data-cart-open class="w-full h-14 rounded-lg bg-ink text-surface text-base font-semibold inline-flex items-center justify-between px-5">
      <span id="bar-count">0 items</span><span id="bar-total">₦0.00</span>
    </button>
  </div>
</form>
<?php if ($crmOn): ?><script src="<?= BASE_URL ?>/assets/js/crm_lookup.js" defer></script><?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/sale.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/js/sale.js') ?>" defer></script>
