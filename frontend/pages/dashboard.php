<?php
$titles = ['sales' => 'Total sales', 'profit' => 'Gross profit', 'expenses' => 'Total expenses'];
$today  = [['Total sales today', money($todayRevenue)], ['Total expenses today', money($todayExpenses)]];
if ($canMoney) $today[] = ['Net profit today', money($todayNet)];
$summary = $todayCount > 0
    ? 'You have recorded ' . $todayCount . ' sale' . ($todayCount === 1 ? '' : 's') . ' today.'
    : 'No sales recorded yet today.';
$stockTotal = max(1, $okCount + $lowCount + $outCount);
$share = fn(int $n): float => round($n / $stockTotal * 100, 2);
$heroBtn = 'inline-flex items-center justify-center gap-2 flex-1 sm:flex-none h-11 px-4 rounded-lg text-base font-semibold transition-colors';
?>
<div class="dash space-y-5">

  <section class="dash-hero rounded-lg p-5 sm:p-7 text-white">
    <div class="flex flex-wrap items-start gap-x-6 gap-y-4">
      <div class="min-w-0 flex-1 basis-full sm:basis-0">
        <p class="text-sm text-white/70"><?= date('l, j F Y') ?></p>
        <h2 class="mt-1 text-2xl font-bold tracking-tight leading-tight"><?= e($greet . ($uname !== '' ? ', ' . $uname : '')) ?></h2>
        <p class="mt-1 text-base text-white/80"><?= e($summary) ?></p>
      </div>
      <div class="flex flex-wrap gap-3 order-last sm:order-none w-full sm:w-auto">
        <?php if ($crmUrl): ?>
        <a href="<?= e($crmUrl) ?>" class="<?= $heroBtn ?> bg-white/10 text-white hover:bg-white/20"><?= ui_icon('users', 'w-5 h-5') ?> Customers</a>
        <?php endif; ?>
        <?php if ($canSell): ?>
        <a href="<?= BASE_URL ?>/sales.php?action=new" class="<?= $heroBtn ?> bg-white text-[#0B3D2E] hover:bg-white/90"><?= ui_icon('plus', 'w-5 h-5', 2) ?> New sale</a>
        <?php endif; ?>
      </div>
      <dl class="mt-2 basis-full grid grid-cols-2 gap-4 sm:gap-0 sm:flex sm:divide-x sm:divide-white/15">
        <?php foreach ($today as $i => [$label, $value]): ?>
        <div class="<?= $i ? 'sm:px-8' : 'sm:pr-8' ?>">
          <dt class="text-sm text-white/70"><?= $label ?></dt>
          <dd class="mt-1 text-2xl font-bold tabular-nums tracking-tight"><?= $value ?></dd>
        </div>
        <?php endforeach; ?>
      </dl>
    </div>
  </section>

  <section class="grid grid-cols-2 <?= count($month) === 3 ? 'xl:grid-cols-4' : 'xl:grid-cols-3' ?> gap-5" aria-label="Last 30 days">
    <?php foreach ($month as $key => $m) {
        echo bz_stat([
            'title' => $titles[$key], 'value' => money($m['total']), 'note' => 'Last 30 days',
            'side'  => bz_trend($m['change'], $key === 'expenses'),
            'spark' => $m['points'], 'sparkTone' => $key === 'expenses' ? 'text-ink-3' : 'text-primary',
        ]);
    }
    ob_start(); ?>
    <svg class="block w-full h-2 rounded-full overflow-hidden" viewBox="0 0 100 2" preserveAspectRatio="none" role="img" aria-label="<?= $okCount ?> in stock, <?= $lowCount ?> low, <?= $outCount ?> out">
      <rect width="100" height="2" class="fill-surface-3"/>
      <rect width="<?= $share($okCount) ?>" height="2" class="fill-success"/>
      <rect x="<?= $share($okCount) ?>" width="<?= $share($lowCount) ?>" height="2" class="fill-warning"/>
      <rect x="<?= $share($okCount) + $share($lowCount) ?>" width="<?= $share($outCount) ?>" height="2" class="fill-danger"/>
    </svg>
    <p class="mt-2 text-sm text-ink-2"><?= $okCount ?> in stock · <?= $lowCount ?> low · <?= $outCount ?> out</p>
    <?php
    echo bz_stat([
        'title'  => $stockValue !== null ? 'Total stock value' : 'Total products',
        'value'  => $stockValue !== null ? money($stockValue) : number_format($totalProducts),
        'note'   => $stockValue !== null ? number_format($totalProducts) . ' products, at cost price' : 'Products in your list',
        'side'   => bz_link('View', BASE_URL . '/inventory.php'),
        'footer' => ob_get_clean(),
    ]); ?>
  </section>

  <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
    <?php ob_start(); ?>
    <span class="inline-flex items-center gap-2 text-sm text-ink-2"><i class="w-2.5 h-2.5 rounded-sm bg-primary"></i>Sales</span>
    <span class="inline-flex items-center gap-2 text-sm text-ink-2"><i class="w-2.5 h-2.5 rounded-sm bg-warning"></i>Expenses</span>
    <?= bz_card_open(['title' => 'Sales and expenses', 'note' => 'Last 30 days', 'action' => ob_get_clean(), 'class' => $canMoney ? 'xl:col-span-2' : 'xl:col-span-3']) ?>
      <div class="relative h-64 sm:h-72"><canvas id="dash-chart" data-chart='<?= e(json_encode($chart)) ?>'></canvas></div>
    <?= bz_card_close() ?>
    <?php if ($canMoney): ?>
    <?= bz_card_open(['title' => 'Gross profit', 'note' => 'Last 30 days']) ?>
      <div class="relative h-64 sm:h-72"><canvas id="dash-profit"></canvas></div>
    <?= bz_card_close() ?>
    <?php endif; ?>
  </div>

  <div class="grid grid-cols-1 <?= $canSales ? 'xl:grid-cols-3' : '' ?> gap-5">
    <?php if ($canSales): ?>
    <?= bz_card_open(['title' => 'Recent sales', 'pad' => false, 'class' => 'xl:col-span-2', 'action' => $recentSales ? bz_link('View all', BASE_URL . '/sales.php') : '']) ?>
      <?php if ($recentSales): ?>
      <?= bz_table_open(['Sale', 'Date', 'Customer', 'Status', ['Total', 'right']]) ?>
        <?php foreach ($recentSales as $s): $done = $s['status'] === 'completed'; ?>
        <tr class="<?= bz_tr_class() ?>">
          <td class="<?= bz_td_class() ?>"><a href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$s['id'] ?>" class="font-semibold text-primary-strong hover:underline">#<?= (int)$s['id'] ?></a></td>
          <td class="<?= bz_td_class('muted') ?> whitespace-nowrap"><?= date('j M, g:i a', strtotime($s['created_at'])) ?></td>
          <td class="<?= bz_td_class('muted') ?>"><?= e($s['customer_name'] ?: 'Walk-in') ?></td>
          <td class="<?= bz_td_class() ?>"><?= bz_badge($done ? 'Completed' : 'Voided', $done ? 'success' : 'danger') ?></td>
          <td class="<?= bz_td_class('right') ?> font-semibold text-ink"><?= money($s['gross_total'] ?: $s['revenue']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
      <?php else: ?>
      <?= bz_empty('No sales yet.', $canSell ? bz_button('Record your first sale', ['href' => BASE_URL . '/sales.php?action=new']) : '') ?>
      <?php endif; ?>
    <?= bz_card_close() ?>
    <?php endif; ?>

    <?= bz_card_open(['title' => 'Needs restocking', 'pad' => false, 'action' => $lowStock ? bz_link('View all', BASE_URL . '/inventory.php') : '']) ?>
      <?php if ($lowStock): ?>
      <ul class="px-5 pb-3 divide-y divide-line">
        <?php foreach (array_slice($lowStock, 0, 5) as $p): $out = (float)$p['quantity'] <= 0; ?>
        <li class="flex items-center gap-3 py-3">
          <div class="min-w-0 flex-1">
            <p class="text-base font-medium text-ink truncate"><?= e($p['name']) ?></p>
            <p class="text-sm text-ink-3"><?= number_format((float)$p['quantity']) ?> left · reorder at <?= number_format((float)$p['reorder_level']) ?></p>
          </div>
          <?= bz_badge($out ? 'Out' : 'Low', $out ? 'danger' : 'warning') ?>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php else: ?>
      <?= bz_empty('Every product is well stocked.') ?>
      <?php endif; ?>
    <?= bz_card_close() ?>
  </div>
</div>
<script src="<?= BASE_URL ?>/assets/js/dashboard.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/js/dashboard.js') ?>" defer></script>
