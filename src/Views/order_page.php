<?php
/**
 * The public order page markup (included by public/order.php). One step at a time on a phone, two columns on a desktop.
 * The JavaScript (assets/js/order.js) builds the product picker, preview and order summary from the JSON block below;
 * without it the page falls back to a plain form (a list of number boxes, then the details).
 *
 * Expects: $biz $slug $pageUrl $errors $old $done $catalogue $byCat $title $statusText $fmt $qtyTx $initial $hasQty $reopen $assetV
 * The steps are data-driven (data-step sections + the progress list), so a payment step can be added later as step 3.
 */
$v = static fn(string $file): string => BASE_URL . '/assets/' . $file . '?v=' . ($assetV($file));
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
  <meta name="robots" content="noindex">
  <meta name="theme-color" content="#F6F7FA">
  <title><?= e($title) ?></title>
  <link rel="stylesheet" href="<?= e($v('vendor/app.css')) ?>">
  <link rel="stylesheet" href="<?= e($v('css/order.css')) ?>">
  <script src="<?= e($v('js/order.js')) ?>" defer></script>
</head>
<body class="o-body">
<div class="o-bg" aria-hidden="true"></div>

<?php if ($done || isset($_GET['sent']) || !$biz['open'] || !$catalogue): ?>
<div class="o-shell o-shell-narrow">
  <header class="o-brand">
    <span class="o-avatar" aria-hidden="true"><?= e($initial) ?></span>
    <div class="min-w-0"><p class="o-eyebrow">Order from</p><h1 class="o-brand-name"><?= e($biz['business_name']) ?></h1></div>
  </header>

  <?php if ($done): ?>
  <main class="o-card o-done">
    <span class="o-check" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.5l4.5 4.5L19 7.5"/></svg></span>
    <h2 class="o-title">Order sent, <?= e(explode(' ', trim($done['customer_name']))[0]) ?>!</h2>
    <p class="o-muted"><?= e($done['business_name']) ?> will call or message <strong class="o-mono"><?= e($done['customer_phone']) ?></strong> to arrange payment and pick-up or delivery.</p>

    <div class="o-code">
      <p class="o-eyebrow">Your order code</p>
      <p class="o-code-value"><?= e($done['ref']) ?></p>
      <button type="button" class="o-btn o-btn-soft o-btn-sm" data-copy="<?= e($done['ref']) ?>">Copy code</button>
      <p class="o-hint">Quote this code when the shop contacts you.</p>
    </div>

    <p class="o-pill-note"><?= e($statusText[$done['status']] ?? $done['status']) ?>. Nothing has been paid yet.</p>

    <ul class="o-lines">
      <?php foreach ($done['lines'] as $l): ?>
      <li><span><?= e($l['product_name']) ?> <span class="o-muted">x <?= e($qtyTx($l['quantity'])) ?></span></span><span class="o-mono"><?= $fmt((int)$l['line_total_kobo']) ?></span></li>
      <?php endforeach; ?>
      <li class="o-lines-total"><span>Total</span><span class="o-mono"><?= $fmt((int)$done['total_kobo']) ?></span></li>
    </ul>
    <p class="o-hint">Prices are as shown when you ordered. The shop confirms what is in stock.</p>
    <a href="<?= e($pageUrl) ?>" class="o-btn o-btn-ghost">Make another order</a>
  </main>
  <?php elseif (isset($_GET['sent'])): ?>
  <main class="o-card o-done"><h2 class="o-title">Order sent</h2><p class="o-muted">Thank you. The shop will contact you.</p></main>
  <?php elseif (!$biz['open']): ?>
  <main class="o-card o-done"><h2 class="o-title">Not taking orders right now</h2><p class="o-muted">Please contact <?= e($biz['business_name']) ?> directly.</p></main>
  <?php else: ?>
  <main class="o-card o-done"><h2 class="o-title">Nothing to order yet</h2><p class="o-muted">There is nothing in stock right now. Please check again later.</p></main>
  <?php endif; ?>
  <footer class="o-foot">Powered by BIZLQ</footer>
</div>

<?php else: ?>
<form method="POST" action="<?= BASE_URL ?>/order.php?b=<?= e(rawurlencode($slug)) ?>" id="order-form" class="o-shell o-has-bar" data-slug="<?= e($slug) ?>" novalidate>
  <?= CSRF::field() ?>
  <div class="hidden" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
  <div id="o-hidden"></div>

  <header class="o-top">
    <div class="o-brand">
      <span class="o-avatar" aria-hidden="true"><?= e($initial) ?></span>
      <div class="min-w-0">
        <p class="o-eyebrow">Order from</p>
        <h1 class="o-brand-name"><?= e($biz['business_name']) ?></h1>
      </div>
    </div>
    <ol class="o-progress" id="o-progress" aria-label="Progress">
      <li class="is-current" data-for="1"><span class="o-dot">1</span><span class="o-plabel">Items</span></li>
      <li data-for="2"><span class="o-dot">2</span><span class="o-plabel">Your details</span></li>
    </ol>
  </header>

  <?php foreach ($errors as $er): ?><div class="o-alert" role="alert"><?= e($er) ?></div><?php endforeach; ?>

  <div class="o-layout">
    <main class="o-main">

      <!-- Step 1: choose items -->
      <section class="o-step is-active" data-step="1" aria-labelledby="o-h1">
        <h2 id="o-h1" class="o-title">What would you like?</h2>
        <?php if (!empty($biz['order_intro'])): ?><p class="o-muted"><?= e($biz['order_intro']) ?></p><?php endif; ?>

        <!-- Plain list: only for people without JavaScript -->
        <div class="o-nojs">
          <?php foreach ($byCat as $cat => $products): ?>
          <h3 class="o-eyebrow o-nojs-cat"><?= e($cat) ?></h3>
          <ul class="o-nojs-list">
            <?php foreach ($products as $p): $pid = (int)$p['id']; $q = $old['qty'][$pid] ?? ''; ?>
            <li><span><strong><?= e($p['name']) ?></strong> <span class="o-mono"><?= $fmt((int)$p['price_kobo']) ?></span> <span class="o-muted">per <?= e($p['unit']) ?></span></span>
              <input type="number" min="0" max="<?= e((string)min((float)$p['quantity'], OrderModel::MAX_QTY)) ?>" step="1" name="qty[<?= $pid ?>]" value="<?= e((string)$q) ?>" placeholder="0" aria-label="Quantity of <?= e($p['name']) ?>"></li>
            <?php endforeach; ?>
          </ul>
          <?php endforeach; ?>
        </div>

        <!-- Picker, preview (built by the script) -->
        <div class="o-picker" id="o-picker" hidden>
          <button type="button" class="o-select" id="o-select" aria-haspopup="listbox" aria-expanded="false" aria-controls="o-pop">
            <span class="o-select-thumb" id="o-select-thumb" aria-hidden="true"></span>
            <span class="o-select-text"><span class="o-select-label" id="o-select-label">Choose products</span><span class="o-select-sub" id="o-select-sub"><?= count($catalogue) ?> available</span></span>
            <svg class="o-chev" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 8l5 5 5-5"/></svg>
          </button>
          <div class="o-backdrop" id="o-pop-backdrop" hidden></div>
          <div class="o-pop" id="o-pop" hidden>
            <div class="o-pop-head">
              <label for="o-search" class="sr-only">Search products</label>
              <svg class="o-search-ico" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="9" cy="9" r="6"/><path d="M14 14l4 4"/></svg>
              <input id="o-search" type="search" placeholder="Search products" autocomplete="off" class="o-search">
              <button type="button" class="o-pop-close" id="o-pop-close" aria-label="Close list">Done</button>
            </div>
            <ul class="o-options" id="o-options" role="listbox" aria-label="Products"></ul>
            <p class="o-noresult" id="o-noresult" hidden>No product matches that.</p>
          </div>
        </div>

        <div class="o-picked o-card" id="o-picked" hidden>
          <div class="o-picked-head">
            <h3 class="o-picked-title">Selected <span class="o-count" id="o-picked-count">0</span></h3>
            <button type="button" class="o-link" id="o-clear">Clear all</button>
          </div>
          <ul class="o-picked-list" id="o-picked-list" aria-live="polite"></ul>
        </div>
        <p class="o-empty-picked" id="o-empty-picked" hidden>Products you choose appear here, so you can set how many of each.</p>
      </section>

      <!-- Step 2: details -->
      <section class="o-step" data-step="2" aria-labelledby="o-h2">
        <h2 id="o-h2" class="o-title">Where should the shop reach you?</h2>
        <p class="o-muted">Just your name and phone number. <?= e($biz['business_name']) ?> will use them to confirm this order.</p>
        <div class="o-fields">
          <label class="o-field"><span>Your name</span>
            <input id="o-name" name="name" required maxlength="160" autocomplete="name" value="<?= e($old['name']) ?>" placeholder="e.g. Ada Obi"></label>
          <label class="o-field"><span>Your phone number</span>
            <input id="o-phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0803 123 4567" value="<?= e($old['phone']) ?>" class="o-mono"></label>
          <label class="o-field"><span>Note for the shop <em>(optional)</em></span>
            <textarea id="o-note" name="note" rows="3" maxlength="500" placeholder="Delivery address, a time that suits you..."><?= e($old['note']) ?></textarea></label>
        </div>
        <p id="o-err" class="o-alert" role="alert" hidden></p>
        <p class="o-assure"><svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path d="M10 1.5l7 2.6v5.2c0 4.2-2.9 7.3-7 9.2-4.1-1.9-7-5-7-9.2V4.1l7-2.6Zm-1 9.7L6.8 9l-1.1 1.1L9 13.4l5.3-5.3-1.1-1.1L9 11.2Z"/></svg>
          <span><strong>Nothing is paid on this page.</strong> The shop confirms your order, then arranges payment with you.</span></p>
      </section>

      <!-- Actions: inline on a desktop, a bar at the bottom on a phone -->
      <div class="o-actions" id="o-actions">
        <button type="button" class="o-pill" id="o-pill" hidden aria-haspopup="dialog"><span class="o-pill-count" id="o-pill-count">0</span><span class="o-pill-total" id="o-pill-total"></span></button>
        <button type="button" class="o-btn o-btn-ghost" id="o-back" hidden>Back</button>
        <button type="button" class="o-btn o-btn-primary" id="o-next">Continue</button>
        <button type="submit" class="o-btn o-btn-primary" id="o-send" hidden>Send my order</button>
      </div>
    </main>

    <!-- Order summary: a column on a desktop, a sheet on a phone -->
    <div class="o-backdrop" id="o-sum-backdrop" hidden></div>
    <aside class="o-aside" id="o-aside" aria-labelledby="o-sum-title">
      <div class="o-card o-sum">
        <div class="o-sum-head">
          <h2 id="o-sum-title" class="o-sum-title">Your order</h2>
          <span class="o-count" id="o-sum-count">0 items</span>
          <button type="button" class="o-pop-close" id="o-sum-close" hidden>Close</button>
        </div>
        <ul class="o-sum-list" id="o-sum-list" aria-live="polite"></ul>
        <p class="o-sum-empty" id="o-sum-empty">Your order is empty. Pick a product to start.</p>
        <div class="o-sum-total"><span>Total</span><strong class="o-mono" id="o-sum-total">0</strong></div>
        <button type="button" class="o-btn o-btn-primary o-sum-go" id="o-sum-next">Continue</button>
        <p class="o-hint">Prices as shown today. The shop confirms stock.</p>
      </div>
    </aside>
  </div>

  <script type="application/json" id="o-data" nonce="<?= csp_nonce() ?>"><?= json_encode([
      'currency' => html_entity_decode(CURRENCY_SYMBOL, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
      'initial'  => (object)array_map('floatval', array_filter($old['qty'], fn($q) => is_numeric($q) && (float)$q > 0)),
      'reopen'   => $reopen,
      'hasQty'   => $hasQty,
      'products' => array_map(fn($p) => [
          'id' => (int)$p['id'], 'name' => (string)$p['name'], 'unit' => (string)$p['unit'], 'cat' => (string)$p['category'],
          'price' => (int)$p['price_kobo'], 'max' => (float)min((float)$p['quantity'], OrderModel::MAX_QTY), 'low' => (float)$p['quantity'] <= 5,
          'img' => !empty($p['image_path']) ? BASE_URL . '/' . ltrim((string)$p['image_path'], '/') : null,
          'desc' => mb_substr(trim((string)($p['description'] ?? '')), 0, 220),
      ], $catalogue),
  ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?></script>
  <footer class="o-foot">Powered by BIZLQ</footer>
</form>
<?php endif; ?>
</body>
</html>
