<?php
/**
 * The public order page markup (included by public/order.php). Mobile first, plain form without JavaScript;
 * assets/js/order.js adds search, categories, an Add button, the cart bar and the review sheet.
 * Expects: $biz $slug $pageUrl $errors $old $done $catalogue $byCat $title $statusText $fmt $qtyTx $initial $tint $hasQty $reopen
 */
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <meta name="theme-color" content="#08281F">
  <title><?= e($title) ?></title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/order.css">
  <script src="<?= BASE_URL ?>/assets/js/order.js" defer></script>
</head>
<body class="bg-canvas text-ink antialiased">

<header class="bg-shell text-shell-fg">
  <div class="max-w-2xl mx-auto px-4 pt-6 pb-7">
    <div class="flex items-center gap-3">
      <span class="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-primary text-primary-fg text-xl font-extrabold" aria-hidden="true"><?= e($initial) ?></span>
      <div class="min-w-0">
        <p class="text-[11px] font-bold uppercase tracking-widest text-shell-muted">Order from</p>
        <h1 class="text-2xl font-extrabold tracking-tight leading-tight truncate"><?= e($biz['business_name']) ?></h1>
      </div>
    </div>
    <?php if (!empty($biz['order_intro'])): ?><p class="mt-3 text-sm text-shell-muted"><?= e($biz['order_intro']) ?></p><?php endif; ?>
    <?php if (!$done && $biz['open'] && !isset($_GET['sent'])): ?>
    <ol class="mt-5 grid grid-cols-3 gap-2 text-center text-[11px] font-semibold text-shell-muted" aria-label="How it works">
      <li class="rounded-xl bg-shell-2 px-2 py-2"><span class="block text-shell-fg text-sm font-extrabold">1</span>Pick items</li>
      <li class="rounded-xl bg-shell-2 px-2 py-2"><span class="block text-shell-fg text-sm font-extrabold">2</span>Send your order</li>
      <li class="rounded-xl bg-shell-2 px-2 py-2"><span class="block text-shell-fg text-sm font-extrabold">3</span>Shop contacts you</li>
    </ol>
    <?php endif; ?>
  </div>
</header>

<?php if ($done): ?>
<main class="max-w-2xl mx-auto px-4 py-6">
  <div class="bg-surface rounded-3xl border border-line shadow-md p-6 text-center">
    <span class="mx-auto grid h-14 w-14 place-items-center rounded-full bg-success-bg text-success-fg" aria-hidden="true">
      <svg class="h-7 w-7" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg>
    </span>
    <h2 class="mt-4 text-2xl font-extrabold tracking-tight">Order sent, <?= e(explode(' ', trim($done['customer_name']))[0]) ?>!</h2>
    <p class="mt-1 text-sm text-ink-2"><?= e($done['business_name']) ?> will call or message <span class="font-mono font-semibold text-ink"><?= e($done['customer_phone']) ?></span> to arrange payment and pick-up or delivery.</p>

    <div class="mt-5 rounded-2xl bg-surface-2 px-4 py-4">
      <p class="text-[11px] font-bold uppercase tracking-widest text-ink-2">Your order code</p>
      <p class="mt-1 font-mono text-4xl font-bold tracking-[.25em] text-ink"><?= e($done['ref']) ?></p>
      <button type="button" data-copy="<?= e($done['ref']) ?>" class="mt-2 rounded-lg border border-line-2 bg-surface px-3 py-1.5 text-xs font-bold hover:bg-surface-3">Copy code</button>
      <p class="mt-2 text-xs text-ink-2">Quote this code when the shop contacts you.</p>
    </div>

    <p class="mt-5 inline-block rounded-full bg-warning-bg px-3 py-1 text-xs font-bold text-warning-fg"><?= e($statusText[$done['status']] ?? $done['status']) ?>. Nothing has been paid yet.</p>

    <ul class="mt-5 divide-y divide-line text-left text-sm">
      <?php foreach ($done['lines'] as $l): ?>
      <li class="flex justify-between gap-3 py-2.5"><span><?= e($l['product_name']) ?> <span class="text-ink-2">x <?= e($qtyTx($l['quantity'])) ?></span></span><span class="font-mono"><?= $fmt((int)$l['line_total_kobo']) ?></span></li>
      <?php endforeach; ?>
      <li class="flex justify-between gap-3 py-3 text-base font-extrabold"><span>Total</span><span class="font-mono"><?= $fmt((int)$done['total_kobo']) ?></span></li>
    </ul>
    <p class="text-xs text-ink-2">Prices are as shown when you ordered. The shop confirms what is in stock.</p>
    <a href="<?= e($pageUrl) ?>" class="mt-5 inline-block rounded-xl border border-line-2 px-5 py-3 text-sm font-bold hover:bg-surface-2">Make another order</a>
  </div>
</main>

<?php elseif (isset($_GET['sent'])): ?>
<main class="max-w-2xl mx-auto px-4 py-6"><div class="bg-surface rounded-3xl border border-line p-6 text-center"><h2 class="text-xl font-extrabold">Order sent</h2><p class="mt-1 text-sm text-ink-2">Thank you. The shop will contact you.</p></div></main>

<?php elseif (!$biz['open']): ?>
<main class="max-w-2xl mx-auto px-4 py-6"><div class="bg-surface rounded-3xl border border-line p-6 text-center"><h2 class="text-xl font-extrabold">Not taking orders right now</h2><p class="mt-1 text-sm text-ink-2">Please contact <?= e($biz['business_name']) ?> directly.</p></div></main>

<?php elseif (!$catalogue): ?>
<main class="max-w-2xl mx-auto px-4 py-6"><div class="bg-surface rounded-3xl border border-line p-6 text-center"><h2 class="text-xl font-extrabold">Nothing to order yet</h2><p class="mt-1 text-sm text-ink-2">There is nothing in stock right now. Please check again later.</p></div></main>

<?php else: ?>
<form method="POST" action="<?= BASE_URL ?>/order.php?b=<?= e(rawurlencode($slug)) ?>" id="order-form" data-slug="<?= e($slug) ?>" data-reopen="<?= $reopen ? '1' : '0' ?>" data-has-qty="<?= $hasQty ? '1' : '0' ?>" novalidate>
  <?= CSRF::field() ?>
  <div class="hidden" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

  <!-- Search and categories (shown by the script; the full list works without it) -->
  <div class="sticky top-0 z-20 border-b border-line bg-canvas" id="o-toolbar" hidden>
    <div class="max-w-2xl mx-auto px-4 pt-3 pb-2">
      <label for="o-search" class="sr-only">Search items</label>
      <div class="relative">
        <svg class="pointer-events-none absolute left-3 top-1/2 h-5 w-5 -translate-y-1/2 text-ink-3" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="9" r="6"/><path d="M14 14l4 4"/></svg>
        <input id="o-search" type="search" placeholder="Search <?= count($catalogue) ?> items" autocomplete="off" class="h-11 w-full rounded-xl border border-line-2 bg-surface pl-10 pr-3 text-[16px]">
      </div>
      <div class="o-chips mt-2 flex gap-2 overflow-x-auto pb-1" id="o-chips" aria-label="Categories"></div>
    </div>
  </div>

  <main class="max-w-2xl mx-auto px-4 py-5 pb-32">
    <?php foreach ($errors as $er): ?><div class="mb-4 rounded-xl border border-danger-border bg-danger-bg px-4 py-3 text-sm font-semibold text-danger-fg" role="alert"><?= e($er) ?></div><?php endforeach; ?>

    <div id="o-list" class="space-y-6">
    <?php foreach ($byCat as $cat => $products): ?>
      <section data-cat-section data-cat="<?= e($cat) ?>" aria-label="<?= e($cat) ?>">
        <h2 class="mb-2 px-1 text-[11px] font-bold uppercase tracking-widest text-ink-2"><?= e($cat) ?> <span class="font-mono text-ink-3">(<?= count($products) ?>)</span></h2>
        <ul class="space-y-2">
        <?php foreach ($products as $p):
            $pid = (int)$p['id']; $q = $old['qty'][$pid] ?? '';
            $max = (float)min((float)$p['quantity'], OrderModel::MAX_QTY); $low = (float)$p['quantity'] <= 5; ?>
          <li class="o-card flex items-center gap-3 rounded-2xl border border-line bg-surface p-3" data-product data-name="<?= e(mb_strtolower($p['name'])) ?>" data-label="<?= e($p['name']) ?>" data-price="<?= (int)$p['price_kobo'] ?>" data-max="<?= e((string)$max) ?>">
            <?php if (!empty($p['image_path'])): ?>
              <img src="<?= BASE_URL ?>/<?= e($p['image_path']) ?>" alt="" loading="lazy" class="h-14 w-14 shrink-0 rounded-xl border border-line object-cover sm:h-16 sm:w-16">
            <?php else: ?>
              <span class="grid h-14 w-14 shrink-0 place-items-center rounded-xl text-xl font-extrabold sm:h-16 sm:w-16 <?= $tint($p['name']) ?>" aria-hidden="true"><?= e(mb_strtoupper(mb_substr(trim($p['name']), 0, 1))) ?></span>
            <?php endif; ?>
            <div class="min-w-0 flex-1">
              <p class="font-bold leading-snug"><?= e($p['name']) ?></p>
              <p class="text-sm"><span class="font-mono text-[13px] font-semibold break-all"><?= $fmt((int)$p['price_kobo']) ?></span> <span class="text-ink-2">per <?= e($p['unit']) ?></span></p>
              <?php if ($low): ?><p class="text-xs font-bold text-warning-fg">Only a few left</p><?php endif; ?>
              <p class="text-xs font-bold text-warning-fg" data-line hidden></p>
            </div>
            <div class="shrink-0">
              <button type="button" data-add hidden class="h-11 rounded-xl bg-primary px-5 text-sm font-extrabold text-primary-fg hover:bg-primary-strong" aria-label="Add <?= e($p['name']) ?>">Add</button>
              <div data-stepper class="flex items-center gap-1">
                <button type="button" data-step="-1" class="grid h-9 w-9 place-items-center rounded-xl border border-line-2 text-lg font-bold hover:bg-surface-2" aria-label="One less <?= e($p['name']) ?>">&minus;</button>
                <input type="number" inputmode="decimal" min="0" max="<?= e((string)$max) ?>" step="1" name="qty[<?= $pid ?>]" value="<?= e((string)$q) ?>" placeholder="0" class="h-9 w-11 rounded-xl border border-line-2 bg-surface text-center font-mono font-bold" aria-label="Quantity of <?= e($p['name']) ?>">
                <button type="button" data-step="1" class="grid h-9 w-9 place-items-center rounded-xl bg-primary text-lg font-bold text-primary-fg hover:bg-primary-strong" aria-label="One more <?= e($p['name']) ?>">+</button>
              </div>
            </div>
          </li>
        <?php endforeach; ?>
        </ul>
      </section>
    <?php endforeach; ?>
    </div>
    <p id="o-empty" class="hidden rounded-2xl border border-dashed border-line-2 p-6 text-center text-sm text-ink-2">No item matches your search.</p>
  </main>

  <!-- Cart bar (appears once something is chosen) -->
  <div id="o-cartbar" class="o-cartbar fixed inset-x-0 bottom-0 z-30 px-3 pb-3" hidden>
    <button type="button" id="o-open" class="mx-auto flex w-full max-w-2xl items-center justify-between gap-3 rounded-2xl bg-shell px-5 py-4 text-shell-fg shadow-lg">
      <span class="flex items-center gap-3">
        <span class="grid h-8 min-w-8 place-items-center rounded-full bg-primary px-2 font-mono text-sm font-extrabold text-primary-fg" id="o-count">0</span>
        <span class="text-sm font-bold">Review order</span>
      </span>
      <span class="font-mono text-lg font-extrabold" id="o-total-bar"></span>
    </button>
  </div>

  <!-- Review and details: a sheet with the script, a plain section without it -->
  <div id="o-backdrop" class="o-backdrop" hidden></div>
  <section id="o-checkout" class="max-w-2xl mx-auto px-4 pb-10" aria-labelledby="o-checkout-title">
    <div class="o-sheet-inner rounded-3xl border border-line bg-surface p-5 shadow-lg">
      <div class="flex items-center justify-between">
        <h2 id="o-checkout-title" class="text-lg font-extrabold">Your order</h2>
        <button type="button" id="o-close" hidden class="h-9 rounded-lg px-3 text-sm font-bold text-ink-2 hover:bg-surface-2">Close</button>
      </div>
      <ul id="o-summary" class="mt-3 divide-y divide-line text-sm" aria-live="polite"></ul>
      <p id="o-summary-empty" class="mt-3 hidden rounded-xl bg-surface-2 p-4 text-center text-sm text-ink-2">Nothing chosen yet. Close this and tap Add on the items you want.</p>
      <div class="mt-2 flex items-center justify-between border-t-2 border-ink pt-3"><span class="font-extrabold">Total</span><span id="o-total" class="font-mono text-xl font-extrabold">0</span></div>

      <div class="mt-5 space-y-4">
        <div>
          <label for="o-name" class="mb-1 block text-xs font-bold text-ink-2">Your name</label>
          <input id="o-name" name="name" required maxlength="160" autocomplete="name" value="<?= e($old['name']) ?>" class="h-12 w-full rounded-xl border border-line-2 bg-surface px-3 text-[16px]">
        </div>
        <div>
          <label for="o-phone" class="mb-1 block text-xs font-bold text-ink-2">Your phone number</label>
          <input id="o-phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0803 123 4567" value="<?= e($old['phone']) ?>" class="h-12 w-full rounded-xl border border-line-2 bg-surface px-3 font-mono text-[16px]">
          <p class="mt-1 text-xs text-ink-2">So the shop can reach you about this order.</p>
        </div>
        <div>
          <label for="o-note" class="mb-1 block text-xs font-bold text-ink-2">Note for the shop (optional)</label>
          <textarea id="o-note" name="note" rows="2" maxlength="500" placeholder="Delivery address, a time that suits you..." class="w-full rounded-xl border border-line-2 bg-surface px-3 py-2 text-[16px]"><?= e($old['note']) ?></textarea>
        </div>
      </div>
      <p id="o-err" class="mt-4 hidden rounded-xl border border-danger-border bg-danger-bg px-3 py-2 text-sm font-semibold text-danger-fg" role="alert"></p>
      <p class="mt-4 rounded-xl bg-surface-2 p-3 text-xs text-ink-2"><?= e($biz['business_name']) ?> will see your name and phone number. <strong class="text-ink">Nothing is paid on this page.</strong> The shop confirms your order and arranges payment with you.</p>
      <button type="submit" id="o-send" class="mt-4 h-14 w-full rounded-2xl bg-primary text-base font-extrabold text-primary-fg hover:bg-primary-strong">Send my order</button>
    </div>
  </section>
</form>
<?php endif; ?>

<footer class="max-w-2xl mx-auto px-4 pb-24 pt-2 text-center text-xs text-ink-3">Powered by BIZLQ</footer>
</body>
</html>
