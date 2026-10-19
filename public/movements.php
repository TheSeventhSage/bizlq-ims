<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$tenantId = Tenant::id();
$cats     = InventoryModel::CATEGORIES;
$cat      = isset($cats[$_GET['cat'] ?? '']) ? $_GET['cat'] : '';
$filters  = [
    'product_id' => Sanitize::int($_GET['product_id'] ?? 0),
    'category'   => $cat,
    'type'       => $_GET['type'] ?? '',
    'from'       => Sanitize::date($_GET['from'] ?? '') ?? date('Y-m-d', strtotime('-7 days')),
    'to'         => Sanitize::date($_GET['to'] ?? '') ?? date('Y-m-d'),
];
$showLoc = class_exists('Tier') && Tier::feature('locations');

if (isset($_GET['export'])) {
    $rows = [];
    $page = 1;
    do {
        $res  = InventoryModel::allMovements($tenantId, $filters, $page);
        $rows = array_merge($rows, $res['data']);
        $page++;
    } while ($page <= $res['pagination']['totalPages']);

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="stock_changes_' . $filters['from'] . '_' . $filters['to'] . '.csv"');
    $out = fopen('php://output', 'w');
    csv_put($out, ['Date/Time', 'Product', 'Unit', 'Category', 'Type', 'Change', 'Balance after', 'Reference', 'Done by', 'Location', 'Notes']);
    foreach ($rows as $r) {
        [$refLabel] = InventoryModel::referenceOf($r['reference_type'] ?? null, $r['reference_id'] ? (int)$r['reference_id'] : null);
        csv_put($out, [
            $r['created_at'], $r['product_name'], $r['unit'],
            $cats[InventoryModel::categoryOf($r['movement_type'])]['label'], InventoryModel::typeLabel($r['movement_type']),
            $r['quantity'], $r['balance_after'] ?? '', $refLabel, $r['done_by'] ?? '', $r['location_name'] ?? ($showLoc ? 'Main' : ''), $r['notes'],
        ]);
    }
    fclose($out);
    exit;
}

$page     = max(1, (int)($_GET['page'] ?? 1));
$result   = InventoryModel::allMovements($tenantId, $filters, $page);
$moves    = $result['data'];
$pg       = $result['pagination'];
$summary  = InventoryModel::categorySummary($tenantId, $filters);
$allCount = array_sum(array_column($summary, 'count'));
$products = ProductModel::allActive();
$keep     = ['product_id' => $filters['product_id'], 'from' => $filters['from'], 'to' => $filters['to']];
$link     = fn(array $extra = []) => BASE_URL . '/movements.php?' . http_build_query(array_filter($keep + $extra, fn($v) => $v !== '' && $v !== 0 && $v !== null));
$baseUrl  = $link(['cat' => $cat, 'type' => $filters['type']]);
$qty      = fn($v) => rtrim(rtrim(number_format((float)$v, 4, '.', ','), '0'), '.');
$typesIn  = $cat ? $cats[$cat]['types'] : array_merge(...array_column($cats, 'types'));

ob_start(); ?>

<!-- Where the stock went, by kind of change -->
<div class="grid grid-cols-2 lg:grid-cols-4 2xl:grid-cols-7 gap-3 mb-5">
  <a href="<?= e($link(['type' => $filters['type']])) ?>"
     class="block min-w-0 rounded-2xl border p-3.5 transition <?= $cat === '' ? 'border-primary bg-primary-soft ring-1 ring-primary' : 'border-line bg-surface hover:bg-surface-2' ?>">
    <p class="text-xs font-bold text-ink-2">All changes</p>
    <p class="mt-1 text-2xl font-extrabold tnum text-ink"><?= number_format($allCount) ?></p>
    <p class="mt-1 text-[11px] text-ink-3">in this period</p>
  </a>
  <?php foreach ($cats as $key => $c): $s = $summary[$key]; ?>
  <a href="<?= e($link(['cat' => $key])) ?>"
     class="block min-w-0 rounded-2xl border p-3.5 transition <?= $cat === $key ? 'border-primary bg-primary-soft ring-1 ring-primary' : 'border-line bg-surface hover:bg-surface-2' ?>"
     title="<?= e($c['hint']) ?>">
    <div class="flex items-center justify-between gap-2">
      <p class="text-xs font-bold text-ink-2"><?= e($c['label']) ?></p>
      <span class="rounded-md px-1.5 py-0.5 text-[10px] font-bold <?= movementBadge($c['types'][0]) ?>"><?= number_format($s['count']) ?></span>
    </div>
    <p class="mt-1 text-xl font-extrabold tnum <?= $s['net'] < 0 ? 'text-danger-fg' : ($s['net'] > 0 ? 'text-success-fg' : 'text-ink-3') ?>"><?= ($s['net'] > 0 ? '+' : '') . $qty($s['net']) ?></p>
    <p class="mt-1 text-[11px] text-ink-3 tnum">in <?= $qty($s['in']) ?> &middot; out <?= $qty($s['out']) ?></p>
  </a>
  <?php endforeach; ?>
</div>

<form class="flex flex-wrap gap-2 mb-4 items-center" method="GET">
  <?php if ($cat): ?><input type="hidden" name="cat" value="<?= e($cat) ?>"><?php endif; ?>
  <input type="date" name="from" value="<?= e($filters['from']) ?>" class="px-3 py-2 border border-line-2 bg-surface rounded-lg text-sm">
  <span class="text-ink-3 text-sm">to</span>
  <input type="date" name="to" value="<?= e($filters['to']) ?>" class="px-3 py-2 border border-line-2 bg-surface rounded-lg text-sm">
  <select name="type" class="px-3 py-2 border border-line-2 bg-surface rounded-lg text-sm">
    <option value=""><?= $cat ? 'All ' . e(strtolower($cats[$cat]['label'])) : 'All types' ?></option>
    <?php foreach ($typesIn as $t): ?>
    <option value="<?= e($t) ?>" <?= $filters['type'] === $t ? 'selected' : '' ?>><?= e(InventoryModel::typeLabel($t)) ?></option>
    <?php endforeach; ?>
  </select>
  <select name="product_id" class="px-3 py-2 border border-line-2 bg-surface rounded-lg text-sm max-w-[14rem]">
    <option value="">All products</option>
    <?php foreach ($products as $p): ?>
    <option value="<?= $p['id'] ?>" <?= (int)$filters['product_id'] === (int)$p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="px-4 py-2 bg-surface-2 hover:bg-surface-3 rounded-lg text-sm font-semibold">Filter</button>
  <a href="<?= e($baseUrl) ?>&export=1" class="px-4 py-2 border border-line-2 bg-surface rounded-lg text-sm hover:bg-surface-2">Download CSV</a>
</form>

<div class="bg-surface rounded-2xl border border-line shadow-sm overflow-hidden">
  <div class="px-4 py-3 border-b border-line flex items-center justify-between gap-3">
    <h2 class="text-sm font-bold text-ink"><?= $cat ? e($cats[$cat]['label']) : 'Every stock change' ?></h2>
    <p class="text-xs text-ink-3"><?= number_format($pg['total'] ?? count($moves)) ?> shown</p>
  </div>
  <div class="overflow-x-auto">
    <table class="w-full text-sm">
      <thead class="bg-surface-2 border-b border-line">
        <tr class="text-left text-[11px] uppercase tracking-wider text-ink-2">
          <th class="px-4 py-3 font-bold">When</th>
          <th class="px-4 py-3 font-bold">Product</th>
          <th class="px-4 py-3 font-bold">What happened</th>
          <th class="px-4 py-3 font-bold text-right">Change</th>
          <th class="px-4 py-3 font-bold text-right">Balance after</th>
          <th class="px-4 py-3 font-bold">Reference</th>
          <th class="px-4 py-3 font-bold">Done by</th>
          <?php if ($showLoc): ?><th class="px-4 py-3 font-bold">Location</th><?php endif; ?>
          <th class="px-4 py-3 font-bold">Why / notes</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-line">
        <?php if (empty($moves)): ?>
        <tr><td colspan="<?= $showLoc ? 9 : 8 ?>" class="px-4 py-12 text-center text-ink-3">No stock changes match this view.</td></tr>
        <?php else: foreach ($moves as $m):
          $parsed = parseMovementNotes($m['notes'] ?? '');
          $in     = (float)$m['quantity'] >= 0;
          [$refLabel, $refHref] = InventoryModel::referenceOf($m['reference_type'] ?? null, $m['reference_id'] ? (int)$m['reference_id'] : null);
          $when   = strtotime($m['created_at']);
        ?>
        <tr class="hover:bg-surface-2">
          <td class="px-4 py-3 whitespace-nowrap"><span class="block text-ink font-semibold text-xs"><?= e(date('d M Y', $when)) ?></span><span class="block text-ink-3 text-[11px] tnum"><?= e(date('H:i', $when)) ?></span></td>
          <td class="px-4 py-3"><span class="font-semibold text-ink"><?= e($m['product_name']) ?></span> <span class="text-ink-3 text-xs">(<?= e($m['unit']) ?>)</span></td>
          <td class="px-4 py-3 whitespace-nowrap">
            <span class="inline-block rounded-md px-2 py-0.5 text-xs font-bold <?= movementBadge($m['movement_type']) ?>"><?= e(InventoryModel::typeLabel($m['movement_type'])) ?></span>
            <span class="block mt-0.5 text-[11px] text-ink-3"><?= e($cats[InventoryModel::categoryOf($m['movement_type'])]['label']) ?></span>
          </td>
          <td class="px-4 py-3 text-right font-mono font-bold tnum <?= $in ? 'text-success-fg' : 'text-danger-fg' ?>"><?= ($in ? '+' : '') . $qty($m['quantity']) ?></td>
          <td class="px-4 py-3 text-right font-mono tnum text-ink-2"><?= $m['balance_after'] !== null ? $qty($m['balance_after']) : '<span class="text-ink-3">-</span>' ?></td>
          <td class="px-4 py-3 text-xs whitespace-nowrap">
            <?php if ($refHref): ?><a href="<?= BASE_URL ?>/<?= e($refHref) ?>" class="text-info-fg font-semibold hover:underline"><?= e($refLabel) ?></a>
            <?php elseif ($refLabel): ?><span class="text-ink-2"><?= e($refLabel) ?></span>
            <?php else: ?><span class="text-ink-3">-</span><?php endif; ?>
          </td>
          <td class="px-4 py-3 text-xs text-ink-2 whitespace-nowrap"><?= $m['done_by'] ? e($m['done_by']) : '<span class="text-ink-3">System</span>' ?></td>
          <?php if ($showLoc): ?><td class="px-4 py-3 text-xs text-ink-2 whitespace-nowrap"><?= e($m['location_name'] ?? 'Main') ?></td><?php endif; ?>
          <td class="px-4 py-3 text-xs text-ink-2 min-w-[12rem]">
            <?php if ($parsed['reason']): ?><span class="inline-block mr-1 rounded-md px-2 py-0.5 text-[11px] font-bold bg-warning-bg text-warning-fg border border-warning-border"><?= e($parsed['reason']) ?></span><?php endif; ?>
            <?= e($parsed['text']) ?>
          </td>
        </tr>
        <?php endforeach; endif; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pg['totalPages'] > 1): ?>
  <div class="px-4 py-3 border-t border-line"><?= paginationHtml($pg, $baseUrl) ?></div>
  <?php endif; ?>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Stock Changes', 'content' => $content]);
