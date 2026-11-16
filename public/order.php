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
$pageUrl  = 'order.php?b=' . rawurlencode($slug);
$base     = rtrim((string)parse_url(BASE_URL, PHP_URL_PATH), '/');
$errors   = [];
$old      = ['name' => '', 'phone' => '', 'note' => '', 'qty' => []];

// The customer's own confirmation page, found by an unguessable token and only for this business.
$done = null;
if (!empty($_GET['done'])) {
    $done = OrderModel::byToken((string)$_GET['done']);
    if (!$done || (int)$done['tenant_id'] !== $tenantId) $done = null;
}

// "Order the same again" fills the basket from an earlier order of this business.
if (!$done && !empty($_GET['again']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $prev = OrderModel::byToken((string)$_GET['again']);
    if ($prev && (int)$prev['tenant_id'] === $tenantId) {
        foreach ($prev['lines'] as $l) if (!empty($l['product_id'])) $old['qty'][(int)$l['product_id']] = (string)(float)$l['quantity'];
        $old['name'] = (string)$prev['customer_name'];
        $old['phone'] = (string)$prev['customer_phone'];
    }
}

if (!$done && $_SERVER['REQUEST_METHOD'] === 'POST' && $biz['open']) {
    CSRF::require();
    if (trim((string)($_POST['website'] ?? '')) !== '') {
        // A robot filled the hidden field. Look like a success and store nothing.
        header('Location: order.php?b=' . rawurlencode($slug) . '&sent=1'); exit;
    }
    $phoneKey = Phone::normalize((string)($_POST['phone'] ?? '')) ?? 'x';
    if (!RateLimiter::check('order-ip:' . RateLimiter::clientIp(), 10, 3600)
        || !RateLimiter::check("order-ph:{$tenantId}:{$phoneKey}", 6, 3600)) {
        $errors[] = 'Too many orders were sent from your network. Please try again in a while.';
    } else {
        $old = ['name' => (string)($_POST['name'] ?? ''), 'phone' => (string)($_POST['phone'] ?? ''), 'note' => (string)($_POST['note'] ?? ''),
                'qty' => is_array($_POST['qty'] ?? null) ? $_POST['qty'] : []];
        $res = OrderModel::place($tenantId, ['name' => $old['name'], 'phone' => $old['phone'], 'note' => $old['note'], 'qty' => $old['qty']]);
        if ($res['ok']) { header('Location: order.php?b=' . rawurlencode($slug) . '&done=' . $res['token']); exit; }
        $errors[] = $res['error'];
    }
}

$catalogue = (!$done && $biz['open']) ? OrderModel::catalogue($tenantId) : [];
$byCat = [];
foreach ($catalogue as $p) $byCat[$p['category']][] = $p;
$title = $biz['business_name'] . ': order';
$statusText = ['new' => 'Waiting for the shop to confirm', 'confirming' => 'Being confirmed', 'confirmed' => 'Confirmed by the shop', 'cancelled' => 'Cancelled'];

// Naira from kobo, without ".00" on whole amounts. CURRENCY_SYMBOL is an HTML entity, so the result is echoed as it is.
$fmt   = static fn(int $k): string => CURRENCY_SYMBOL . number_format($k / 100, $k % 100 ? 2 : 0);
$qtyTx = static fn($v): string => rtrim(rtrim(number_format((float)$v, 4, '.', ''), '0'), '.');
$initial = mb_strtoupper(mb_substr(trim($biz['business_name']), 0, 1)) ?: 'B';
// Assets carry their file time as a version, so a browser never keeps showing an old script after an update.
$assetV = static fn(string $file): int => (int)@filemtime(__DIR__ . '/assets/' . $file);
$hasQty = array_filter($old['qty'], fn($v) => is_numeric($v) && (float)$v > 0) !== [];
$reopen = $errors && $hasQty;

$brand = Ims\Modules\Settings\Branding::for($tenantId);
require VIEW_PATH . '/order_page.php';
