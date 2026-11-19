<?php
// Stock changes ledger: category cards, filters, table, CSV link.
$total    = (int)($pg['total'] ?? count($moves));
$filtered = $cat !== '' || $filters['type'] !== '' || (int)$filters['product_id'] > 0;
$badgeCls = 'inline-flex items-center h-7 px-2.5 rounded-md text-sm font-medium whitespace-nowrap ';

$productOpts = ['' => 'All products'];
foreach ($products as $p) $productOpts[(int)$p['id']] = $p['name'];
$typeOpts = ['' => $cat ? 'All ' . strtolower($cats[$cat]['label']) : 'All types'];
foreach ($typesIn as $t) $typeOpts[$t] = InventoryModel::typeLabel($t);
$dateIn = fn(string $n, string $label) => bz_input($n, ['type' => 'date', 'value' => $filters[$n], 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);

$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">'
    . bz_select('cat', ['' => 'All groups'] + array_map(fn($c) => $c['label'], $cats), $cat, ['aria-label' => 'Group', 'data-autosubmit' => true, 'class' => 'w-full sm:hidden'])
    . $dateIn('from', 'From date') . $dateIn('to', 'To date')
    . bz_select('type', $typeOpts, $filters['type'], ['aria-label' => 'Type', 'data-autosubmit' => true, 'class' => 'w-full sm:w-44'])
    . bz_select('product_id', $productOpts, (int)$filters['product_id'] ?: '', ['aria-label' => 'Product', 'data-autosubmit' => true, 'class' => 'w-full sm:w-52'])
    . '</form>';
$export = bz_button('Download CSV', ['href' => $baseUrl . '&export=1', 'variant' => 'secondary', 'icon' => 'download', 'class' => 'flex-1 sm:flex-none']);

$cardCls = fn(bool $on) => 'block min-w-0 rounded-2xl border p-4 transition ' . ($on ? 'border-primary bg-primary-soft ring-1 ring-primary' : 'border-line bg-surface hover:bg-surface-2');
$hints = [];
foreach ($cats as $c) $hints[] = [$c['label'], e($c['hint'])];

$heads = ['When', 'Product', 'What happened', ['Change', 'right'], ['Balance after', 'right'], 'Reference', 'Done by'];
if ($showLoc) $heads[] = 'Location';
$heads[] = 'Why / notes';
?>
<?= bz_page('Stock changes', ['subtitle' => ($cat ? $cats[$cat]['label'] : 'Every stock change') . ' · ' . number_format($total) . ($total === 1 ? ' change' : ' changes')]) ?>

<div class="hidden sm:grid grid-cols-2 lg:grid-cols-4 2xl:grid-cols-7 gap-3 mb-4">
  <a href="<?= e($link(['type' => $filters['type']])) ?>" class="<?= $cardCls($cat === '') ?>"<?= $cat === '' ? ' aria-current="true"' : '' ?>>
    <p class="text-sm font-semibold text-ink-2">All changes</p>
    <p class="mt-1 text-2xl font-bold tabular-nums text-ink"><?= number_format($allCount) ?></p>
    <p class="mt-1 text-sm text-ink-3">in this period</p>
  </a>
  <?php foreach ($cats as $key => $c): $s = $summary[$key]; ?>
  <a href="<?= e($link(['cat' => $key])) ?>" class="<?= $cardCls($cat === $key) ?>" title="<?= e($c['hint']) ?>"<?= $cat === $key ? ' aria-current="true"' : '' ?>>
    <p class="text-sm font-semibold text-ink-2"><?= e($c['label']) ?> <span class="font-normal text-ink-3">(<?= number_format($s['count']) ?>)</span></p>
    <p class="mt-1 text-2xl font-bold tabular-nums <?= $s['net'] < 0 ? 'text-danger-fg' : ($s['net'] > 0 ? 'text-success-fg' : 'text-ink-3') ?>"><?= ($s['net'] > 0 ? '+' : '') . $qty($s['net']) ?></p>
    <p class="mt-1 text-sm text-ink-3 tabular-nums">in <?= $qty($s['in']) ?> &middot; out <?= $qty($s['out']) ?></p>
  </a>
  <?php endforeach; ?>
</div>
<div class="mb-4"><?= bz_disclosure('What the groups mean', bz_kv($hints)) ?></div>

<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filterForm, $export) ?>
  <?php if (empty($moves)): ?>
  <?= bz_empty('No stock changes match this view.', $filtered ? bz_button('Show every type', ['href' => $link(), 'variant' => 'secondary']) : '') ?>
  <?php else: ?>
  <?= bz_table_open($heads) ?>
    <?php foreach ($moves as $m):
        $parsed = parseMovementNotes($m['notes'] ?? '');
        $in     = (float)$m['quantity'] >= 0;
        [$refLabel, $refHref] = InventoryModel::referenceOf($m['reference_type'] ?? null, $m['reference_id'] ? (int)$m['reference_id'] : null);
        $when   = strtotime($m['created_at']);
    ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('muted', 'sub') ?> whitespace-nowrap"><?= e(date('j M Y', $when)) ?> <span class="tabular-nums"><?= e(date('H:i', $when)) ?></span></td>
      <td class="<?= bz_td_class('', 'title') ?>"><?= e($m['product_name']) ?> <span class="text-sm font-normal text-ink-3">(<?= e($m['unit']) ?>)</span></td>
      <td class="<?= bz_td_class('', 'state') ?> whitespace-nowrap">
        <span class="<?= $badgeCls . movementBadge($m['movement_type']) ?>"><?= e(InventoryModel::typeLabel($m['movement_type'])) ?></span>
      </td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold <?= $in ? 'text-success-fg' : 'text-danger-fg' ?>"><?= ($in ? '+' : '') . $qty($m['quantity']) ?></td>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= $m['balance_after'] !== null ? $qty($m['balance_after']) : '-' ?></td>
      <td class="<?= bz_td_class() ?> whitespace-nowrap">
        <?php if ($refHref): ?><a href="<?= BASE_URL ?>/<?= e($refHref) ?>" class="font-semibold text-primary-strong hover:underline"><?= e($refLabel) ?></a>
        <?php elseif ($refLabel): ?><span class="text-ink-2"><?= e($refLabel) ?></span>
        <?php else: ?><span class="text-ink-3">-</span><?php endif; ?>
      </td>
      <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= $m['done_by'] ? e($m['done_by']) : 'System' ?></td>
      <?php if ($showLoc): ?><td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= e($m['location_name'] ?? 'Main') ?></td><?php endif; ?>
      <td class="<?= bz_td_class('muted') ?> text-sm">
        <?php if ($parsed['reason']): ?><?= bz_badge($parsed['reason'], 'warning') ?> <?php endif; ?>
        <?= e($parsed['text']) ?>
      </td>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $baseUrl, 'changes') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
