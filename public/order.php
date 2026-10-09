<?php
/**
 * The public order page of one business: /o/<slug> (served here as order.php?b=<slug>). A customer picks items, gives
 * a name and phone, and sends an ORDER REQUEST. Nothing is paid and no stock is held; the business confirms it into a
 * sale from its Orders screen. Needs no sign-in. Off (a plain 404) unless the owner switched it on.
 *
 * Safe for strangers: prices and availability come from the database, only name/price/availability are shown (never cost or
 * exact stock), CSRF-protected, rate limited per network and per phone, honeypot field, open-order caps (OrderModel).
 */
require_once __DIR__ . '/../src/bootstrap.php';

$slug = strtolower((string)($_GET['b'] ?? ''));
$biz  = OrderModel::pageFor($slug);
if (!$biz) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Not found');
}
$tenantId = (int)$biz['id'];
$pageUrl  = BASE_URL . '/order.php?b=' . rawurlencode($slug);
$errors   = [];
$old      = ['name' => '', 'phone' => '', 'note' => '', 'qty' => []];

// The customer's own confirmation page, found by an unguessable token and only for this business.
$done = null;
if (!empty($_GET['done'])) {
    $done = OrderModel::byToken((string)$_GET['done']);
    if (!$done || (int)$done['tenant_id'] !== $tenantId) $done = null;
}

if (!$done && $_SERVER['REQUEST_METHOD'] === 'POST' && $biz['open']) {
    CSRF::require();
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        // A robot filled the hidden field. Look like a success and store nothing.
        redirect('order.php?b=' . rawurlencode($slug) . '&sent=1');
    }
    $phoneKey = Phone::normalize((string)($_POST['phone'] ?? '')) ?? 'x';
    if (!RateLimiter::check('order-ip:' . RateLimiter::clientIp(), 10, 3600)
        || !RateLimiter::check("order-ph:{$tenantId}:{$phoneKey}", 6, 3600)) {
        $errors[] = 'Too many orders were sent from your network. Please try again in a while.';
    } else {
        $old = ['name' => (string)($_POST['name'] ?? ''), 'phone' => (string)($_POST['phone'] ?? ''), 'note' => (string)($_POST['note'] ?? ''),
                'qty' => is_array($_POST['qty'] ?? null) ? $_POST['qty'] : []];
        $res = OrderModel::place($tenantId, ['name' => $old['name'], 'phone' => $old['phone'], 'note' => $old['note'], 'qty' => $old['qty']]);
        if ($res['ok']) redirect('order.php?b=' . rawurlencode($slug) . '&done=' . $res['token']);
        $errors[] = $res['error'];
    }
}

$catalogue = (!$done && $biz['open']) ? OrderModel::catalogue($tenantId) : [];
$byCat = [];
foreach ($catalogue as $p) $byCat[$p['category']][] = $p;
$title = $biz['business_name'] . ': order';
$statusText = ['new' => 'Waiting for the shop to confirm', 'confirming' => 'Being confirmed', 'confirmed' => 'Confirmed by the shop', 'cancelled' => 'Cancelled'];
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="robots" content="noindex">
  <title><?= e($title) ?></title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
  <script src="<?= BASE_URL ?>/assets/js/order.js" defer></script>
</head>
<body class="bg-canvas text-ink antialiased">
<header class="bg-shell text-shell-fg">
  <div class="max-w-2xl mx-auto px-4 py-5">
    <p class="text-xs uppercase tracking-widest text-shell-muted">Order from</p>
    <h1 class="text-2xl font-extrabold tracking-tight"><?= e($biz['business_name']) ?></h1>
    <?php if (!empty($biz['order_intro'])): ?><p class="mt-1 text-sm text-shell-muted"><?= e($biz['order_intro']) ?></p><?php endif; ?>
  </div>
</header>

<main class="max-w-2xl mx-auto px-4 py-6">
<?php if ($done): ?>
  <div class="bg-surface rounded-2xl border border-line shadow-sm p-6">
    <p class="inline-block rounded-md bg-success-bg text-success-fg text-xs font-bold px-2 py-1">Order sent</p>
    <h2 class="mt-3 text-xl font-extrabold">Thank you, <?= e($done['customer_name']) ?>.</h2>
    <p class="mt-1 text-sm text-ink-2">Your order code is <strong class="font-mono text-lg tracking-widest text-ink"><?= e($done['ref']) ?></strong>. Keep it. <?= e($done['business_name']) ?> will call or message <?= e($done['customer_phone']) ?> to arrange payment and pick-up or delivery. Nothing has been paid yet.</p>
    <p class="mt-3 text-sm"><span class="font-semibold">Status:</span> <?= e($statusText[$done['status']] ?? $done['status']) ?></p>
    <ul class="mt-4 divide-y divide-line text-sm">
      <?php foreach ($done['lines'] as $l): ?>
      <li class="flex justify-between gap-3 py-2"><span><?= e($l['product_name']) ?> x <?= e(rtrim(rtrim(number_format((float)$l['quantity'], 2, '.', ''), '0'), '.')) ?></span><span class="font-mono"><?= money((int)$l['line_total_kobo']) ?></span></li>
      <?php endforeach; ?>
      <li class="flex justify-between gap-3 py-3 font-extrabold"><span>Total</span><span class="font-mono"><?= money((int)$done['total_kobo']) ?></span></li>
    </ul>
    <p class="mt-2 text-xs text-ink-2">Prices are as shown when you ordered. The shop confirms what is in stock.</p>
    <a href="<?= e($pageUrl) ?>" class="mt-5 inline-block rounded-lg border border-line-2 px-4 py-2 text-sm font-semibold hover:bg-surface-2">Make another order</a>
  </div>

<?php elseif (isset($_GET['sent'])): ?>
  <div class="bg-surface rounded-2xl border border-line p-6"><h2 class="text-xl font-extrabold">Order sent</h2><p class="mt-1 text-sm text-ink-2">Thank you. The shop will contact you.</p></div>

<?php elseif (!$biz['open']): ?>
  <div class="bg-surface rounded-2xl border border-line p-6"><h2 class="text-xl font-extrabold">Not taking orders right now</h2><p class="mt-1 text-sm text-ink-2">Please contact <?= e($biz['business_name']) ?> directly.</p></div>

<?php elseif (!$catalogue): ?>
  <div class="bg-surface rounded-2xl border border-line p-6"><h2 class="text-xl font-extrabold">Nothing to order yet</h2><p class="mt-1 text-sm text-ink-2">There is nothing in stock to order right now. Please check again later.</p></div>

<?php else: ?>
  <?php foreach ($errors as $er): ?><div class="mb-4 rounded-lg border border-danger-border bg-danger-bg px-4 py-3 text-sm text-danger-fg" role="alert"><?= e($er) ?></div><?php endforeach; ?>
  <form method="POST" action="<?= BASE_URL ?>/order.php?b=<?= e(rawurlencode($slug)) ?>" class="space-y-6" id="order-form">
    <?= CSRF::field() ?>
    <div class="hidden" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

    <?php foreach ($byCat as $cat => $products): ?>
    <section aria-label="<?= e($cat) ?>">
      <h2 class="text-xs font-bold uppercase tracking-widest text-ink-2 mb-2"><?= e($cat) ?></h2>
      <ul class="bg-surface rounded-2xl border border-line divide-y divide-line">
        <?php foreach ($products as $p): $pid = (int)$p['id']; $q = $old['qty'][$pid] ?? ''; ?>
        <li class="flex items-center justify-between gap-3 px-4 py-3" data-line data-price="<?= (int)$p['price_kobo'] ?>">
          <div class="min-w-0">
            <p class="font-semibold truncate"><?= e($p['name']) ?></p>
            <p class="text-sm text-ink-2"><span class="font-mono"><?= money((int)$p['price_kobo']) ?></span> per <?= e($p['unit']) ?></p>
          </div>
          <div class="flex items-center gap-1 shrink-0">
            <button type="button" class="h-10 w-10 rounded-lg border border-line-2 text-lg font-bold hover:bg-surface-2" data-step="-1" aria-label="One less <?= e($p['name']) ?>">-</button>
            <input type="number" inputmode="decimal" min="0" max="<?= min((float)$p['quantity'], OrderModel::MAX_QTY) ?>" step="1" name="qty[<?= $pid ?>]" value="<?= e((string)$q) ?>" placeholder="0"
                   class="h-10 w-16 rounded-lg border border-line-2 bg-surface text-center font-mono" aria-label="Quantity of <?= e($p['name']) ?>">
            <button type="button" class="h-10 w-10 rounded-lg border border-line-2 text-lg font-bold hover:bg-surface-2" data-step="1" aria-label="One more <?= e($p['name']) ?>">+</button>
          </div>
        </li>
        <?php endforeach; ?>
      </ul>
    </section>
    <?php endforeach; ?>

    <section class="bg-surface rounded-2xl border border-line p-4 space-y-4">
      <h2 class="text-sm font-extrabold">Your details</h2>
      <div>
        <label for="o-name" class="block text-xs font-semibold text-ink-2 mb-1">Your name</label>
        <input id="o-name" name="name" required maxlength="160" autocomplete="name" value="<?= e($old['name']) ?>" class="w-full h-11 px-3 rounded-lg border border-line-2 bg-surface">
      </div>
      <div>
        <label for="o-phone" class="block text-xs font-semibold text-ink-2 mb-1">Your phone number</label>
        <input id="o-phone" name="phone" type="tel" required maxlength="20" inputmode="tel" autocomplete="tel" placeholder="0803 123 4567" value="<?= e($old['phone']) ?>" class="w-full h-11 px-3 rounded-lg border border-line-2 bg-surface font-mono">
      </div>
      <div>
        <label for="o-note" class="block text-xs font-semibold text-ink-2 mb-1">Anything the shop should know (optional)</label>
        <textarea id="o-note" name="note" rows="2" maxlength="500" class="w-full px-3 py-2 rounded-lg border border-line-2 bg-surface"><?= e($old['note']) ?></textarea>
      </div>
      <p class="text-xs text-ink-2"><?= e($biz['business_name']) ?> will see your name and phone number so they can reach you about this order. Nothing is paid on this page.</p>
    </section>

    <div class="sticky bottom-0 -mx-4 bg-canvas border-t border-line px-4 py-3 flex items-center justify-between gap-3">
      <p class="text-sm">Total <span id="order-total" class="font-mono font-extrabold text-lg">0</span></p>
      <button type="submit" class="rounded-xl bg-primary px-6 py-3 font-extrabold text-primary-fg hover:bg-primary-strong">Send my order</button>
    </div>
  </form>
<?php endif; ?>
</main>
<footer class="max-w-2xl mx-auto px-4 pb-8 text-xs text-ink-2">Powered by BIZLQ</footer>
</body>
</html>
