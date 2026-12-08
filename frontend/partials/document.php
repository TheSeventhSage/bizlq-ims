<?php
// Shared receipt and invoice design; inline styles survive email.
csp_send(true);

// Lines as quantity times price, then the totals that explain them.
function doc_sale_figures(array $sale, array $items, array $serials = []): array
{
    $rows = []; $sub = 0;
    foreach ($items as $l) {
        $alt = !empty($l['uom_id']) && (float)($l['uom_factor'] ?? 1) > 0;
        $qty = $alt ? (float)$l['uom_quantity'] : (float)$l['quantity'];
        $price = $alt ? Money::mulQty((int)$l['unit_price'], (string)$l['uom_factor']) : (int)$l['unit_price'];
        $amount = Money::mulQty((int)$l['unit_price'], (string)$l['quantity']);
        $sub += $amount;
        $sn = $serials[(int)($l['id'] ?? 0)] ?? [];
        $rows[] = ['name' => $l['product_name'], 'qty' => fmt_qty($qty), 'price' => money($price), 'amount' => money($amount), 'note' => $sn ? 'S/N: ' . implode(', ', $sn) : ''];
    }
    $disc = (int)$sale['discount_total']; $tax = (int)$sale['tax_total']; $gross = (int)$sale['gross_total'];
    $totals = [];
    if ($disc || $tax) $totals[] = ['Subtotal', money($sub), false];
    if ($disc) $totals[] = ['Discount', '−' . money($disc), false];
    if ($tax && $sub - $disc !== $gross) $totals[] = ['Tax', money($tax), false];
    $totals[] = ['Total', money($gross), true];
    if ($tax && $sub - $disc === $gross) $totals[] = ['Includes tax', money($tax), false];
    return [$rows, $totals];
}

function doc_pay_label(array $sale): string
{
    $m = ['cash' => 'Paid in cash', 'pos' => 'Paid by POS', 'transfer' => 'Paid by bank transfer', 'ussd' => 'Paid by USSD', 'split' => 'Split payment', 'credit' => 'On credit'];
    if (($sale['payment_type'] ?? '') === 'credit') return 'On credit';
    return $m[(string)($sale['payment_method'] ?? 'cash')] ?? 'Paid';
}

function doc_render(array $d): string
{
    $accent = $d['color'] ?? '#0E9F6E';
    $ink = '#14161F'; $muted = '#6B7080'; $rule = '#E6E8EE';
    $font = "Georgia,'Times New Roman',serif";
    ob_start(); ?>
<div style="font-family:<?= $font ?>;color:<?= $ink ?>;max-width:680px;margin:0 auto;padding:32px 28px;font-size:14px;line-height:1.5">
  <div style="height:4px;background:<?= e($accent) ?>;border-radius:2px;margin:-8px 0 28px"></div>
  <table role="presentation" style="width:100%;border-collapse:collapse"><tr>
    <td style="vertical-align:top">
      <?php if (!empty($d['logo'])): ?><img src="<?= e($d['logo']) ?>" alt="" style="max-height:56px;max-width:160px;display:block;margin-bottom:10px"><?php endif; ?>
      <div style="font-size:16px;font-weight:700"><?= e($d['business']) ?></div>
    </td>
    <td style="vertical-align:top;text-align:right">
      <div style="font-size:26px;font-weight:700;letter-spacing:-.01em"><?= e($d['kind']) ?></div>
      <div style="color:<?= $muted ?>"><?= e($d['number']) ?></div>
    </td>
  </tr></table>

  <div style="margin:28px 0;padding:18px 20px;border-radius:12px;background:<?= e($d['soft'] ?? '#F3F5F8') ?>">
    <div style="color:<?= $muted ?>;font-size:14px"><?= e($d['headline_label']) ?></div>
    <div style="font-size:26px;font-weight:700;letter-spacing:-.01em;color:<?= e($d['headline_color'] ?? $ink) ?>"><?= $d['headline'] ?></div>
    <?php if (!empty($d['headline_note'])): ?><div style="color:<?= $muted ?>;font-size:14px"><?= e($d['headline_note']) ?></div><?php endif; ?>
  </div>

  <table role="presentation" style="width:100%;border-collapse:collapse;margin-bottom:24px"><tr>
    <?php if (!empty($d['party'])): ?>
    <td style="vertical-align:top;padding-right:16px">
      <div style="color:<?= $muted ?>;font-size:14px"><?= e($d['party_title']) ?></div>
      <?php foreach ($d['party'] as $i => $line): ?><div style="<?= $i === 0 ? 'font-weight:600' : 'color:' . $muted ?>"><?= e($line) ?></div><?php endforeach; ?>
    </td>
    <?php endif; ?>
    <td style="vertical-align:top;text-align:right">
      <?php foreach ($d['meta'] as $label => $value): ?><div><span style="color:<?= $muted ?>"><?= e($label) ?></span> &nbsp;<?= e($value) ?></div><?php endforeach; ?>
    </td>
  </tr></table>

  <table style="width:100%;border-collapse:collapse">
    <thead><tr>
      <th style="text-align:left;font-weight:600;color:<?= $muted ?>;font-size:14px;padding:0 0 8px;border-bottom:1px solid <?= $rule ?>">Item</th>
      <th style="text-align:right;font-weight:600;color:<?= $muted ?>;font-size:14px;padding:0 0 8px 12px;border-bottom:1px solid <?= $rule ?>">Qty</th>
      <th style="text-align:right;font-weight:600;color:<?= $muted ?>;font-size:14px;padding:0 0 8px 12px;border-bottom:1px solid <?= $rule ?>">Price</th>
      <th style="text-align:right;font-weight:600;color:<?= $muted ?>;font-size:14px;padding:0 0 8px 12px;border-bottom:1px solid <?= $rule ?>">Amount</th>
    </tr></thead>
    <tbody>
    <?php if ($d['items']): foreach ($d['items'] as $l): ?>
      <tr>
        <td style="padding:12px 0;border-bottom:1px solid <?= $rule ?>"><?= e($l['name']) ?><?php if (!empty($l['note'])): ?><div style="margin-top:4px;font-size:13px;color:<?= $muted ?>;font-family:monospace;overflow-wrap:anywhere"><?= e($l['note']) ?></div><?php endif; ?></td>
        <td style="padding:12px 0 12px 12px;border-bottom:1px solid <?= $rule ?>;text-align:right;white-space:nowrap"><?= e($l['qty']) ?></td>
        <td style="padding:12px 0 12px 12px;border-bottom:1px solid <?= $rule ?>;text-align:right;white-space:nowrap"><?= $l['price'] ?></td>
        <td style="padding:12px 0 12px 12px;border-bottom:1px solid <?= $rule ?>;text-align:right;white-space:nowrap;font-weight:600"><?= $l['amount'] ?></td>
      </tr>
    <?php endforeach; else: ?>
      <tr><td colspan="4" style="padding:12px 0;color:<?= $muted ?>;border-bottom:1px solid <?= $rule ?>">No item lines</td></tr>
    <?php endif; ?>
    </tbody>
  </table>

  <table role="presentation" style="margin:16px 0 0 auto;border-collapse:collapse;min-width:260px">
    <?php foreach ($d['totals'] as [$label, $value, $strong]): ?>
    <tr>
      <td style="padding:<?= $strong ? '10px' : '4px' ?> 0 4px;<?= $strong ? 'font-weight:700;border-top:1px solid ' . $rule : 'color:' . $muted ?>"><?= e($label) ?></td>
      <td style="padding:<?= $strong ? '10px' : '4px' ?> 0 4px 24px;text-align:right;white-space:nowrap;<?= $strong ? 'font-weight:700;border-top:1px solid ' . $rule : '' ?>"><?= $value ?></td>
    </tr>
    <?php endforeach; ?>
  </table>

  <?php if (!empty($d['notes'])): ?><p style="margin:28px 0 0;color:<?= $muted ?>"><?= e($d['notes']) ?></p><?php endif; ?>
  <p style="margin:36px 0 0;font-weight:600">Thank you for your business.</p>
  <?php if (!empty($d['powered'])): ?><p style="margin:24px 0 0;padding-top:14px;border-top:1px solid <?= $rule ?>;color:<?= $muted ?>;font-size:14px;text-align:center"><a href="<?= e(bizlq_site_url()) ?>" style="color:<?= $muted ?>;text-decoration:none">Powered by <strong style="color:<?= $ink ?>">BIZLQ</strong></a></p><?php endif; ?>
</div>
<?php
    return (string)ob_get_clean();
}

// Screen and print page around a document.
function doc_page(string $title, string $body, string $backUrl, string $actions = '', ?array $flash = null): void
{
    ?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="<?= BASE_URL ?>/assets/core/bizlq-ui.css">
<style>
  body{margin:0;background:#F1F3F7;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif}
  .bar{max-width:680px;margin:0 auto;padding:16px;display:flex;gap:10px;align-items:center}
  .bar .grow{flex:1}
  .btn{min-height:44px;padding:0 18px;border-radius:12px;font-size:14px;font-weight:600;border:0;cursor:pointer;text-decoration:none;display:inline-flex;align-items:center;justify-content:center;font-family:inherit}
  .btn-main{background:#14161F;color:#fff}
  .btn-quiet{background:transparent;color:#14161F}
  .btn-quiet:hover{background:#E4E7EF}
  .sheet{background:#fff;max-width:680px;margin:0 auto 32px;border-radius:16px;box-shadow:0 2px 4px rgba(20,22,31,.05),0 10px 26px -14px rgba(20,22,31,.22)}
  @media (max-width:520px){.sheet{border-radius:0}.bar{padding:12px}}
  @media print{.bar{display:none}body{background:#fff}.sheet{box-shadow:none;margin:0}}
</style>
<script src="<?= BASE_URL ?>/assets/js/ui.js" defer></script>
<script src="<?= BASE_URL ?>/assets/core/bizz.js" defer></script>
<script src="<?= BASE_URL ?>/assets/core/busy.js" defer></script>
</head>
<body>
  <?= $flash ? '<div data-bizz="' . e($flash['type']) . '" hidden>' . e($flash['msg']) . '</div>' : '' ?>
  <div class="bar">
    <a href="<?= e($backUrl) ?>" class="btn btn-quiet">← Back</a>
    <span class="grow"></span>
    <?= $actions ?>
    <button type="button" data-print class="btn btn-main">Print or save PDF</button>
  </div>
  <div class="sheet"><?= $body ?></div>
</body>
</html>
<?php
}
