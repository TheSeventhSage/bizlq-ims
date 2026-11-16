<?php
// New sale: search and tap products, review the cart, record.
/** @var array $cats @var array $saleLocs @var bool $locChoice @var int $mainLocId @var bool $crmOn @var bool $custEnabled @var array $customers */
$cfg = [
    'search' => BASE_URL . '/sales.php?ajax=search', 'scan' => $scanEnabled ? BASE_URL . '/sales.php?ajax=scan' : null,
    'tax' => $taxEnabled, 'uom' => $uomEnabled, 'money' => $canMoney, 'vatInclusive' => $vatInclusive, 'cust' => $custEnabled,
];
$field = 'w-full h-12 px-4 rounded-xl border border-line bg-surface text-base text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
?>
<form method="POST" id="sale-form" action="<?= BASE_URL ?>/sales.php" class="lg:grid lg:grid-cols-[minmax(0,1fr)_400px] lg:gap-6 lg:items-start pb-24 lg:pb-0" data-sale='<?= e(json_encode($cfg)) ?>'>
  <?= CSRF::field() ?>
  <input type="hidden" name="action" value="create_sale">
  <input type="hidden" name="idem_key" value="<?= e(bin2hex(random_bytes(16))) ?>">
  <div id="sale-lines-out" hidden></div>

  <section aria-label="Products" class="min-w-0">
    <div class="flex items-center gap-3 mb-4">
      <a href="<?= BASE_URL ?>/sales.php" class="inline-flex items-center justify-center w-11 h-11 rounded-xl hover:bg-surface-2 text-ink-2" aria-label="Back to sales"><?= ui_icon('chevron-r', 'w-5 h-5 rotate-180', 2) ?></a>
      <h1 class="text-2xl font-extrabold tracking-tight text-ink">New sale</h1>
      <?php if ($locChoice): ?>
      <select name="location_id" id="sale-location" aria-label="Sell from" class="ml-auto h-11 px-3 rounded-xl border border-line bg-surface text-sm text-ink">
        <?php foreach ($saleLocs as $l): ?><option value="<?= (int)$l['id'] ?>" <?= (int)$l['id'] === $mainLocId ? 'selected' : '' ?>><?= e($l['name']) ?></option><?php endforeach; ?>
      </select>
      <?php endif; ?>
    </div>

    <div class="relative">
      <span class="absolute left-4 top-1/2 -translate-y-1/2 text-ink-3"><?= ui_icon('search', 'w-5 h-5', 2) ?></span>
      <input id="sale-search" type="search" autocomplete="off" autofocus enterkeyhint="search"
             placeholder="<?= $scanEnabled ? 'Search or scan a product' : 'Search products' ?>" aria-label="Search products"
             class="<?= $field ?> pl-12">
    </div>

    <?php if ($cats): ?>
    <div id="sale-cats" class="mt-3 -mx-1 px-1 flex gap-2 overflow-x-auto pb-1" role="group" aria-label="Categories">
      <button type="button" data-cat="0" aria-pressed="true" class="shrink-0 h-10 px-4 rounded-full text-sm font-semibold border border-line bg-ink text-surface">All</button>
      <?php foreach ($cats as $c): ?>
      <button type="button" data-cat="<?= (int)$c['id'] ?>" aria-pressed="false" class="shrink-0 h-10 px-4 rounded-full text-sm font-semibold border border-line bg-surface text-ink-2 hover:bg-surface-2"><?= e($c['name']) ?></button>
      <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <p id="sale-status" class="mt-4 text-sm text-ink-3" role="status" aria-live="polite"></p>
    <div id="sale-grid" class="mt-2 grid grid-cols-2 sm:grid-cols-3 xl:grid-cols-4 gap-3"></div>
  </section>

  <aside id="sale-cart" aria-label="This sale"
         class="hidden lg:block fixed lg:sticky inset-0 lg:inset-auto lg:top-4 z-40 lg:z-auto bg-canvas lg:bg-transparent overflow-y-auto lg:overflow-visible">
    <div class="min-h-full lg:min-h-0 bg-surface lg:rounded-2xl lg:border lg:border-line lg:shadow-sm p-4 sm:p-5 flex flex-col">
      <div class="flex items-center gap-3 mb-3">
        <h2 class="text-lg font-bold text-ink">This sale</h2>
        <span id="cart-count" class="text-sm text-ink-3"></span>
        <button type="button" data-cart-close class="lg:hidden ml-auto inline-flex items-center justify-center w-11 h-11 rounded-xl hover:bg-surface-2" aria-label="Close"><?= ui_icon('x', 'w-5 h-5', 2) ?></button>
      </div>

      <p id="cart-empty" class="py-10 text-center text-ink-3">Tap a product to add it.</p>
      <ul id="cart-lines" class="divide-y divide-line"></ul>

      <div class="mt-4 space-y-3">
        <details id="cart-customer" class="rounded-xl border border-line">
          <summary class="list-none cursor-pointer flex items-center gap-2 min-h-[48px] px-4 text-sm font-semibold text-ink">
            <?= ui_icon('users', 'w-5 h-5 text-ink-3', 1.8) ?><span id="cust-summary">Add customer</span><span class="ml-auto text-ink-3 text-xs">Optional</span>
          </summary>
          <div class="px-4 pb-4 space-y-3">
            <?php if ($crmOn): ?>
            <div>
              <label for="customer-phone" class="block text-sm font-medium text-ink-2 mb-1">Phone</label>
              <input type="tel" name="customer_phone" id="customer-phone" maxlength="30" autocomplete="off" placeholder="0803 123 4567"
                     data-crm-lookup="<?= BASE_URL ?>/customer_lookup.php" data-crm-name="customer-name" data-crm-label="crm-label" class="<?= $field ?>">
              <p id="crm-label" class="text-sm text-ink-3 mt-1 min-h-[1.25rem]"></p>
            </div>
            <div>
              <label for="customer-name" class="block text-sm font-medium text-ink-2 mb-1">Name</label>
              <input type="text" name="customer_name" id="customer-name" maxlength="160" class="<?= $field ?>">
            </div>
            <?php endif; ?>
            <?php if ($custEnabled): ?>
            <div>
              <label for="customer-id" class="block text-sm font-medium text-ink-2 mb-1">Account customer</label>
              <select name="customer_id" id="customer-id" class="<?= $field ?>">
                <option value="">Walk-in</option>
                <?php foreach ($customers as $c): ?><option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?></option><?php endforeach; ?>
              </select>
            </div>
            <label class="flex items-center gap-3 min-h-[44px] text-sm text-ink"><input type="checkbox" id="pay-credit" name="payment_type" value="credit" class="h-5 w-5 rounded border-line"> Sell on credit (raises an invoice)</label>
            <div id="credit-due" hidden>
              <label for="due-date" class="block text-sm font-medium text-ink-2 mb-1">Due date</label>
              <input type="date" name="due_date" id="due-date" min="<?= date('Y-m-d') ?>" class="<?= $field ?>">
            </div>
            <?php endif; ?>
            <?php if (!$crmOn && !$custEnabled): ?><p class="text-sm text-ink-3">Turn on Customers to save who bought.</p><?php endif; ?>
          </div>
        </details>

        <fieldset>
          <legend class="text-sm font-medium text-ink-2 mb-2">Paid by</legend>
          <div class="grid grid-cols-4 gap-2" id="pay-methods">
            <?php foreach (['cash' => 'Cash', 'pos' => 'POS', 'transfer' => 'Transfer', 'ussd' => 'USSD'] as $val => $lbl): ?>
            <label class="relative">
              <input type="radio" name="payment_method" value="<?= $val ?>" <?= $val === 'cash' ? 'checked' : '' ?> class="peer sr-only">
              <span class="flex items-center justify-center h-12 rounded-xl border border-line text-sm font-semibold text-ink-2 cursor-pointer peer-checked:border-ink peer-checked:bg-ink peer-checked:text-surface peer-focus-visible:ring-2 peer-focus-visible:ring-primary"><?= $lbl ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </fieldset>

        <details class="rounded-xl border border-line">
          <summary class="list-none cursor-pointer flex items-center min-h-[48px] px-4 text-sm font-semibold text-ink">More options</summary>
          <div class="px-4 pb-4 space-y-3">
            <?php if ($taxEnabled): ?>
            <div>
              <label for="order-discount" class="block text-sm font-medium text-ink-2 mb-1">Discount on the whole sale (₦)</label>
              <input type="number" name="order_discount" id="order-discount" step="0.01" min="0" value="0" class="<?= $field ?>">
            </div>
            <?php endif; ?>
            <div>
              <label for="sale-notes" class="block text-sm font-medium text-ink-2 mb-1">Note</label>
              <input type="text" name="notes" id="sale-notes" maxlength="500" class="<?= $field ?>">
            </div>
            <label class="flex items-center gap-3 min-h-[44px] text-sm text-ink"><input type="checkbox" name="free_items" value="1" class="h-5 w-5 rounded border-line"> Includes a free item</label>
            <?php if (Permission::can('credit.override')): ?>
            <label class="flex items-center gap-3 min-h-[44px] text-sm text-ink"><input type="checkbox" name="credit_override" value="1" class="h-5 w-5 rounded border-line"> Allow over the credit limit</label>
            <?php endif; ?>
          </div>
        </details>
      </div>

      <dl id="cart-totals" class="mt-5 space-y-1.5 text-sm"></dl>

      <div class="mt-auto pt-5 sticky bottom-0 bg-surface pb-1">
        <button type="submit" id="sale-submit" disabled
                class="w-full h-14 rounded-2xl bg-primary text-primary-fg text-base font-bold shadow-sm hover:bg-primary-strong disabled:opacity-40 disabled:cursor-not-allowed inline-flex items-center justify-center">
          Record sale
        </button>
      </div>
    </div>
  </aside>

  <div id="sale-bar" class="lg:hidden fixed bottom-0 inset-x-0 z-30 p-3 bg-surface border-t border-line" hidden>
    <button type="button" data-cart-open class="w-full h-14 rounded-2xl bg-primary text-primary-fg text-base font-bold inline-flex items-center justify-between px-5">
      <span id="bar-count">0 items</span><span id="bar-total">₦0.00</span>
    </button>
  </div>
</form>
<?php if ($crmOn): ?><script src="<?= BASE_URL ?>/assets/js/crm_lookup.js" defer></script><?php endif; ?>
<script src="<?= BASE_URL ?>/assets/js/sale.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/js/sale.js') ?>" defer></script>
