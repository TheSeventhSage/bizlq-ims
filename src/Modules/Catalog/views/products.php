<?php
// Product list: search, category filter, sort; cost columns only with financials.view.
/** @var Bizlq\Core\Kernel\View $v */
$in = 'rounded-lg border border-line bg-surface px-3 py-2 text-sm text-ink focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20';
$qs = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['search' => $f['search'], 'category_id' => $f['category_id'] ?: null, 'sort' => $f['sort'], 'dir' => $f['dir']], $over), fn($x) => $x !== null && $x !== ''));
$sortLink = function (string $key, string $label) use ($f, $qs, $v) {
    $dir = ($f['sort'] === $key && $f['dir'] === 'asc') ? 'desc' : 'asc';
    $mark = $f['sort'] === $key ? ($f['dir'] === 'asc' ? ' ↑' : ' ↓') : '';
    return '<a href="' . $v->e($qs(['sort' => $key, 'dir' => $dir, 'page' => null])) . '" class="hover:text-ink">' . $v->e($label) . $mark . '</a>';
};
$naira = fn(int $k) => '₦' . number_format($k / 100, 2);
$qty = fn($q) => rtrim(rtrim(number_format((float)$q, 4, '.', ','), '0'), '.');
$actions = ui_export($url . '/export' . $qs(['sort' => null, 'dir' => null])) . ($canManage ? ui_btn('Add product', ['href' => $url . '/new', 'icon' => 'plus']) : '');
?>
<?= ui_page_header('Products', ['subtitle' => number_format($pg['total']) . ' product(s)', 'actions' => $actions]) ?>
<form method="get" action="<?= $v->e($url) ?>" class="mb-4 flex flex-wrap gap-3 items-end">
  <?= ui_field('<input id="p_q" name="search" value="' . $v->e($f['search']) . '" placeholder="Name or SKU" class="w-56 ' . $in . '">', ['label' => 'Search', 'for' => 'p_q']) ?>
  <?php $opts = '<option value="">All categories</option>'; foreach ($categories as $c) $opts .= '<option value="' . (int)$c['id'] . '"' . ((int)$f['category_id'] === (int)$c['id'] ? ' selected' : '') . '>' . $v->e($c['name']) . '</option>'; ?>
  <?= ui_field('<select id="p_c" name="category_id" class="' . $in . '" data-autosubmit>' . $opts . '</select>', ['label' => 'Category', 'for' => 'p_c']) ?>
  <?= ui_btn('Filter', ['type' => 'submit', 'variant' => 'ghost']) ?>
</form>
<?= ui_panel_open(['pad' => false]) ?>
<?php if (!$rows): ?>
  <?= ui_empty(['title' => 'No products found', 'body' => $f['search'] || $f['category_id'] ? 'Try another search or category.' : 'Add your first product to start selling.']) ?>
<?php else: ?>
  <?php $heads = [['label' => $sortLink('name', 'Product')], ['label' => $sortLink('category', 'Category')], ['label' => $sortLink('price', 'Price'), 'align' => 'right']];
        if ($money) { $heads[] = ['label' => $sortLink('cost', 'Cost'), 'align' => 'right']; $heads[] = ['label' => 'Margin', 'align' => 'right']; }
        $heads[] = ['label' => $sortLink('stock', 'In stock'), 'align' => 'right']; $heads[] = ['label' => '']; ?>
  <div class="overflow-x-auto"><table class="w-full min-w-[640px] text-sm">
    <thead><tr class="bg-surface-2 text-left text-xs font-bold uppercase tracking-wide text-ink-3">
      <?php foreach ($heads as $h): ?><th class="px-4 py-3 <?= ($h['align'] ?? '') === 'right' ? 'text-right' : '' ?>"><?= $h['label'] ?></th><?php endforeach; ?>
    </tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $low = (float)$r['quantity'] <= (int)$r['reorder_level']; ?>
      <tr class="border-t border-line">
        <td class="px-4 py-3"><div class="flex items-center gap-3">
          <?php if ($r['image_path']): ?><img src="<?= $v->e(\Ims\Kernel\Urls::to($r['image_path'])) ?>" alt="" class="w-9 h-9 rounded-lg object-cover border border-line"><?php endif; ?>
          <span class="font-semibold text-ink"><?= $v->e($r['name']) ?></span></div></td>
        <td class="px-4 py-3 text-ink-2"><?= $v->e($r['category_name']) ?></td>
        <td class="px-4 py-3 text-right tnum"><?= $naira((int)$r['selling_price']) ?></td>
        <?php if ($money): ?>
          <td class="px-4 py-3 text-right tnum text-ink-2"><?= $naira((int)$r['cost_price']) ?></td>
          <td class="px-4 py-3 text-right tnum"><?= $r['margin_pct'] === null ? '-' : $v->e(number_format($r['margin_pct'], 1)) . '%' ?></td>
        <?php endif; ?>
        <td class="px-4 py-3 text-right tnum <?= $low ? 'text-warning-fg font-semibold' : '' ?>"><?= $v->e($qty($r['quantity'])) ?> <span class="text-ink-3 text-xs"><?= $v->e($r['unit']) ?></span></td>
        <td class="px-4 py-3 text-right whitespace-nowrap">
          <?php if ($canManage): ?>
            <a href="<?= $v->e($url . '/' . (int)$r['id'] . '/edit') ?>" class="text-sm font-semibold text-primary">Edit</a>
            <form method="post" action="<?= $v->e($url . '/' . (int)$r['id'] . '/delete') ?>" class="inline" data-confirm="Remove <?= $v->e($r['name']) ?>? Its history stays.">
              <input type="hidden" name="csrf_token" value="<?= $v->e($csrf) ?>"><button type="submit" class="ml-3 text-sm font-semibold text-danger">Remove</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
<?php endif; ?>
<?= ui_panel_close() ?>
<?= paginationHtml($pg, $v->e($url . $qs(['page' => null]))) ?>
