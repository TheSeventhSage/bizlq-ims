<?php
// Product list: search, category filter, sortable columns.
/** @var Bizlq\Core\Kernel\View $v */
$qs = fn(array $over) => '?' . http_build_query(array_filter(array_merge(['search' => $f['search'], 'category_id' => $f['category_id'] ?: null, 'sort' => $f['sort'], 'dir' => $f['dir']], $over), fn($x) => $x !== null && $x !== ''));
$sort = fn(string $key): array => [$url . $qs(['sort' => $key, 'dir' => ($f['sort'] === $key && $f['dir'] === 'asc') ? 'desc' : 'asc', 'page' => null]), $f['sort'] === $key ? $f['dir'] : ''];
$qty  = fn($q) => rtrim(rtrim(number_format((float)$q, 4, '.', ','), '0'), '.');
$filtered = $f['search'] !== '' || $f['category_id'];

$filters = '<form method="get" action="' . e($url) . '" class="flex flex-1 flex-wrap gap-3 min-w-0">'
    . bz_search('p_q', 'Search products', ['name' => 'search', 'value' => $f['search']])
    . bz_select('category_id', ['' => 'All categories'] + array_column($categories, 'name', 'id'), $f['category_id'] ?: '', ['aria-label' => 'Category', 'data-autosubmit' => true, 'class' => 'w-full sm:w-48'])
    . '</form>';
$actions = bz_button('Export', ['href' => $url . '/export' . $qs(['sort' => null, 'dir' => null]), 'variant' => 'secondary', 'icon' => 'download', 'class' => 'flex-1 sm:flex-none'])
    . ($canManage ? bz_button('Add product', ['href' => $url . '/new', 'icon' => 'plus', 'class' => 'flex-1 sm:flex-none']) : '');

$heads = [['Product', 'sort' => $sort('name')], ['Category', 'sort' => $sort('category')], ['Price', 'right', 'sort' => $sort('price')]];
if ($money) { $heads[] = ['Cost', 'right', 'sort' => $sort('cost')]; $heads[] = ['Margin', 'right']; }
$heads[] = ['In stock', 'sort' => $sort('stock')];
if ($canManage) $heads[] = '';
?>
<?= bz_page('Products', ['subtitle' => number_format($pg['total']) . ((int)$pg['total'] === 1 ? ' product' : ' products')]) ?>
<?= bz_card_open(['pad' => false, 'class' => 'overflow-hidden']) ?>
  <?= bz_toolbar($filters, $actions) ?>
  <?php if (!$rows): ?>
  <?= $filtered
      ? bz_empty('No products match this search.', bz_button('Clear search', ['href' => $url, 'variant' => 'secondary']))
      : bz_empty('No products yet.', $canManage ? bz_button('Add your first product', ['href' => $url . '/new', 'icon' => 'plus']) : '') ?>
  <?php else: ?>
  <?= bz_table_open($heads) ?>
    <?php foreach ($rows as $r):
        $q = (float)$r['quantity'];
        $tone = $q <= 0 ? 'danger' : ($q <= (int)$r['reorder_level'] ? 'warning' : 'success'); ?>
    <tr class="<?= bz_tr_class() ?>">
      <td class="<?= bz_td_class('', 'title') ?>"><span class="flex items-center gap-3">
        <?php if ($r['image_path']): ?><img src="<?= e(\Ims\Kernel\Urls::to($r['image_path'])) ?>" alt="" class="hidden sm:block w-9 h-9 rounded-lg object-cover border border-line"><?php endif; ?>
        <span class="[overflow-wrap:anywhere]"><?= e($r['name']) ?></span></span></td>
      <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($r['category_name']) ?></td>
      <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money((int)$r['selling_price']) ?></td>
      <?php if ($money): ?>
      <td class="<?= bz_td_class('right') ?> text-ink-2"><?= money((int)$r['cost_price']) ?></td>
      <td class="<?= bz_td_class('right') ?>"><?= $r['margin_pct'] === null ? '-' : e(number_format($r['margin_pct'], 1)) . '%' ?></td>
      <?php endif; ?>
      <td class="<?= bz_td_class('', 'state') ?>"><?= bz_badge($q <= 0 ? 'Out of stock' : $qty($q) . ' ' . $r['unit'], $tone) ?></td>
      <?php if ($canManage): ?>
      <td class="<?= bz_td_class('', 'actions') ?>"><?= bz_menu([
          bz_menu_link('Edit', $url . '/' . (int)$r['id'] . '/edit'),
          bz_menu_post('Remove', $url . '/' . (int)$r['id'] . '/delete', [], ['confirm' => 'Remove ' . $r['name'] . '? Its history stays.', 'danger' => true]),
      ]) ?></td>
      <?php endif; ?>
    </tr>
    <?php endforeach; ?>
  <?= bz_table_close() ?>
  <?= bz_pagination($pg, $url . $qs(['page' => null]), 'products') ?>
  <?php endif; ?>
<?= bz_card_close() ?>
