<?php
$card  = 'bg-surface border border-line rounded-lg shadow-sm';
$titles = ['sales' => 'Total sales', 'profit' => 'Gross profit', 'expenses' => 'Total expenses'];
$today = [['Total sales today', money($todayRevenue)], ['Total expenses today', money($todayExpenses)]];
if ($canMoney) $today[] = ['Net profit today', money($todayNet)];
$summary = $todayCount > 0
    ? 'You have recorded ' . $todayCount . ' sale' . ($todayCount === 1 ? '' : 's') . ' today.'
    : 'No sales recorded yet today.';
$stockTotal = max(1, $okCount + $lowCount + $outCount);
?>
<div class="dash space-y-5">

  <section class="dash-hero rounded-lg p-5 sm:p-7 text-white">
    <div class="flex flex-wrap items-start gap-x-6 gap-y-4">
      <div class="min-w-0 flex-1 basis-full sm:basis-0">
        <p class="text-sm text-white/70"><?= date('l, j F Y') ?></p>
        <h1 class="mt-1 text-2xl lg:text-[28px] font-extrabold tracking-tight leading-tight"><?= e($greet . ($uname !== '' ? ', ' . $uname : '')) ?></h1>
        <p class="mt-1 text-base text-white/80"><?= e($summary) ?></p>
      </div>
      <div class="flex flex-wrap gap-3 order-last sm:order-none w-full sm:w-auto">
        <?php if ($crmUrl): ?>
        <a href="<?= e($crmUrl) ?>" class="inline-flex items-center gap-2 flex-1 sm:flex-none justify-center h-11 px-4 rounded-lg bg-white/10 text-base font-semibold text-white hover:bg-white/20 transition-colors"><?= ui_icon('users', 'w-5 h-5') ?> Customers</a>
        <?php endif; ?>
        <?php if ($canSell): ?>
        <a href="<?= BASE_URL ?>/sales.php?action=new" class="inline-flex items-center gap-2 flex-1 sm:flex-none justify-center h-11 px-4 rounded-lg bg-white text-base font-semibold text-[#0B3D2E] hover:bg-white/90 transition-colors"><?= ui_icon('plus', 'w-5 h-5', 2) ?> New sale</a>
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

  <section class="grid grid-cols-1 sm:grid-cols-2 <?= count($month) === 3 ? 'xl:grid-cols-4' : 'xl:grid-cols-3' ?> gap-5" aria-label="Last 30 days">
    <?php foreach ($month as $key => $m): ?>
    <div class="<?= $card ?> p-5">
      <div class="flex items-center justify-between gap-3 min-h-[28px]">
        <h2 class="text-base font-semibold text-ink"><?= $titles[$key] ?></h2>
        <?= ui_trend($m['change'], $key === 'expenses') ?>
      </div>
      <p class="mt-2 text-2xl font-bold text-ink tabular-nums tracking-tight"><?= money($m['total']) ?></p>
      <p class="text-sm text-ink-3">Last 30 days</p>
      <div class="mt-4 h-12 <?= $key === 'expenses' ? 'text-ink-3' : 'text-primary' ?>"><?= ui_spark($m['points']) ?></div>
    </div>
    <?php endforeach; ?>

    <div class="<?= $card ?> p-5 flex flex-col">
      <div class="flex items-center justify-between gap-3 min-h-[28px]">
        <h2 class="text-base font-semibold text-ink"><?= $stockValue !== null ? 'Total stock value' : 'Total products' ?></h2>
        <a href="<?= BASE_URL ?>/inventory.php" class="text-sm font-semibold text-primary-strong hover:underline">View</a>
      </div>
      <p class="mt-2 text-2xl font-bold text-ink tabular-nums tracking-tight"><?= $stockValue !== null ? money($stockValue) : number_format($totalProducts) ?></p>
      <p class="text-sm text-ink-3"><?= $stockValue !== null ? number_format($totalProducts) . ' products, at cost price' : 'Products in your list' ?></p>
      <div class="mt-auto pt-4">
        <div class="flex h-2 rounded-full overflow-hidden bg-surface-3" role="img" aria-label="<?= $okCount ?> in stock, <?= $lowCount ?> low, <?= $outCount ?> out">
          <span class="bg-success" style="width:<?= round($okCount / $stockTotal * 100, 1) ?>%"></span>
          <span class="bg-warning" style="width:<?= round($lowCount / $stockTotal * 100, 1) ?>%"></span>
          <span class="bg-danger" style="width:<?= round($outCount / $stockTotal * 100, 1) ?>%"></span>
        </div>
        <p class="mt-2 text-sm text-ink-2"><?= $okCount ?> in stock · <?= $lowCount ?> low · <?= $outCount ?> out</p>
      </div>
    </div>
  </section>

  <section class="grid grid-cols-1 xl:grid-cols-3 gap-5">
    <div class="<?= $card ?> <?= $canMoney ? 'xl:col-span-2' : 'xl:col-span-3' ?> p-5">
      <div class="flex flex-wrap items-center gap-x-5 gap-y-1">
        <h2 class="text-base font-semibold text-ink">Sales and expenses</h2>
        <p class="text-sm text-ink-3 mr-auto">Last 30 days</p>
        <span class="inline-flex items-center gap-2 text-sm text-ink-2"><i class="w-2.5 h-2.5 rounded-sm bg-primary"></i>Sales</span>
        <span class="inline-flex items-center gap-2 text-sm text-ink-2"><i class="w-2.5 h-2.5 rounded-sm bg-warning"></i>Expenses</span>
      </div>
      <div class="relative mt-4 h-64 sm:h-72"><canvas id="dash-chart" data-chart='<?= e(json_encode($chart)) ?>'></canvas></div>
    </div>
    <?php if ($canMoney): ?>
    <div class="<?= $card ?> p-5">
      <div class="flex flex-wrap items-center gap-x-5 gap-y-1">
        <h2 class="text-base font-semibold text-ink">Gross profit</h2>
        <p class="text-sm text-ink-3">Last 30 days</p>
      </div>
      <div class="relative mt-4 h-64 sm:h-72"><canvas id="dash-profit"></canvas></div>
    </div>
    <?php endif; ?>
  </section>

  <section class="grid grid-cols-1 <?= $canSales ? 'xl:grid-cols-3' : '' ?> gap-5">
    <div class="<?= $card ?> flex flex-col">
      <div class="flex items-center justify-between gap-3 px-5 pt-5">
        <h2 class="text-base font-semibold text-ink">Needs restocking</h2>
        <?php if ($lowStock): ?><a href="<?= BASE_URL ?>/inventory.php" class="text-sm font-semibold text-primary-strong hover:underline">View all</a><?php endif; ?>
      </div>
      <?php if ($lowStock): ?>
      <ul class="mt-2 px-5 pb-3 divide-y divide-line">
        <?php foreach (array_slice($lowStock, 0, 5) as $p): $out = (float)$p['quantity'] <= 0; ?>
        <li class="flex items-center gap-3 py-3">
          <div class="min-w-0 flex-1">
            <p class="text-base font-medium text-ink truncate"><?= e($p['name']) ?></p>
            <p class="text-sm text-ink-3"><?= number_format((float)$p['quantity']) ?> left · reorder at <?= number_format((float)$p['reorder_level']) ?></p>
          </div>
          <span class="inline-flex items-center h-7 px-2.5 rounded-md text-sm font-medium <?= $out ? 'bg-danger-bg text-danger-fg' : 'bg-warning-bg text-warning-fg' ?>"><?= $out ? 'Out' : 'Low' ?></span>
        </li>
        <?php endforeach; ?>
      </ul>
      <?php else: ?>
      <p class="px-5 py-10 text-base text-ink-3">Every product is well stocked.</p>
      <?php endif; ?>
    </div>

    <?php if ($canSales): ?>
    <div class="<?= $card ?> xl:col-span-2 xl:order-first">
    <div class="flex items-center justify-between gap-3 px-5 py-4">
      <h2 class="text-base font-semibold text-ink">Recent sales</h2>
      <?php if ($recentSales): ?><a href="<?= BASE_URL ?>/sales.php" class="text-sm font-semibold text-primary-strong hover:underline">View all</a><?php endif; ?>
    </div>
    <?php if ($recentSales): ?>
    <table class="w-full text-base">
      <thead class="bg-surface-2 text-left text-sm text-ink-3">
        <tr>
          <th class="px-5 py-2.5 font-medium">Sale</th>
          <th class="px-5 py-2.5 font-medium">Date</th>
          <th class="px-5 py-2.5 font-medium">Customer</th>
          <th class="px-5 py-2.5 font-medium">Status</th>
          <th class="px-5 py-2.5 font-medium text-right">Total</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-line">
        <?php foreach ($recentSales as $s): $done = $s['status'] === 'completed'; ?>
        <tr class="hover:bg-surface-2 transition-colors">
          <td class="px-5 py-3"><a href="<?= BASE_URL ?>/sales.php?action=view&amp;id=<?= (int)$s['id'] ?>" class="font-semibold text-primary-strong hover:underline">#<?= (int)$s['id'] ?></a></td>
          <td class="px-5 py-3 text-ink-2 whitespace-nowrap"><?= date('j M, g:i a', strtotime($s['created_at'])) ?></td>
          <td class="px-5 py-3 text-ink-2"><?= e($s['customer_name'] ?: 'Walk-in') ?></td>
          <td class="px-5 py-3"><span class="inline-flex items-center h-7 px-2.5 rounded-md text-sm font-medium <?= $done ? 'bg-success-bg text-success-fg' : 'bg-danger-bg text-danger-fg' ?>"><?= $done ? 'Completed' : 'Voided' ?></span></td>
          <td class="px-5 py-3 text-right font-semibold text-ink tabular-nums whitespace-nowrap"><?= money($s['gross_total'] ?: $s['revenue']) ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php else: ?>
    <div class="px-5 pb-8">
      <p class="text-base text-ink-3">No sales yet.</p>
      <?php if ($canSell): ?><a href="<?= BASE_URL ?>/sales.php?action=new" class="mt-3 inline-flex items-center h-11 px-4 rounded-lg bg-primary text-primary-fg text-base font-semibold hover:bg-primary-strong">Record your first sale</a><?php endif; ?>
    </div>
    <?php endif; ?>
    </div>
    <?php endif; ?>
  </section>
</div>
<script src="<?= BASE_URL ?>/assets/js/dashboard.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/js/dashboard.js') ?>" defer></script>
