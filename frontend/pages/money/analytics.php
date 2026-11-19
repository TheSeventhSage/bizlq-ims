<?php
$tips = [
    'Revenue'       => 'Everything you sold in this period, after returns.',
    'Cost of goods' => 'What the products you sold cost you to buy.',
    'Gross profit'  => 'Revenue minus the cost of goods.',
    'Expenses'      => 'Money spent running the business in this period.',
    'Net profit'    => 'Gross profit minus expenses. What you actually kept.',
];
$costLike = ['Cost of goods', 'Expenses'];
$rangeForm = bz_select('range', $ranges, $range, ['aria-label' => 'Period', 'data-autosubmit' => true, 'class' => 'w-full sm:w-48'])
    . ($range === 'custom'
        ? '<span id="customRange" class="flex w-full sm:w-auto items-center gap-2">'
          . bz_input('from', ['type' => 'date', 'value' => $from, 'aria-label' => 'From', 'data-autosubmit' => true, 'class' => 'sm:w-44'])
          . '<span class="text-sm text-ink-3">to</span>'
          . bz_input('to', ['type' => 'date', 'value' => $to, 'aria-label' => 'To', 'data-autosubmit' => true, 'class' => 'sm:w-44'])
          . '</span>'
        : '');
?>
<?= bz_page('Analytics', ['subtitle' => date('j M Y', strtotime($from)) . ' to ' . date('j M Y', strtotime($to))]) ?>
<div class="space-y-5">

  <?= bz_card_open(['pad' => false]) ?>
    <form method="get" class="flex flex-wrap items-center gap-3 p-4">
      <?= $rangeForm ?>
      <p class="w-full sm:w-auto sm:ml-auto text-sm text-ink-3">Compared with <?= date('j M Y', strtotime($priorFrom)) ?> to <?= date('j M Y', strtotime($priorTo)) ?></p>
    </form>
  <?= bz_card_close() ?>

  <section class="grid grid-cols-2 lg:grid-cols-3 gap-4" aria-label="This period against the one before">
    <?php foreach ($metrics as [$label, $curV, $prevV]):
        $delta = $curV - $prevV;
        $pct   = $prevV != 0 ? round($delta / abs($prevV) * 100, 1) : ($curV > 0 ? 100 : ($curV < 0 ? -100 : 0));
        $name  = ucfirst(strtolower($label));
        $foot  = '';
        if ($name === 'Gross profit') $foot = '<p class="text-sm text-ink-2">Revenue ' . money($cur['revenue']) . ' − Cost of goods ' . money($cur['cogs']) . ' = ' . money($curV) . '</p>';
        if ($name === 'Net profit')   $foot = '<p class="text-sm text-ink-2">Gross profit ' . money($cur['grossProfit']) . ' − Expenses ' . money($curExp) . ' = ' . money($curV) . '</p>';
        echo bz_stat([
            'title'  => $name,
            'value'  => money($curV),
            'note'   => 'Before: ' . html_entity_decode(money($prevV)),
            'side'   => bz_tip($tips[$name] ?? '') . bz_trend((float)$pct, in_array($name, $costLike, true)),
            'footer' => $foot,
        ]);
    endforeach; ?>
  </section>

  <div class="grid grid-cols-1 2xl:grid-cols-2 gap-5">
    <?= bz_card_open(['title' => 'Top 5 by revenue', 'pad' => false]) ?>
      <?php if (empty($top5)): ?>
      <?= bz_empty('No sales in this period.') ?>
      <?php else: ?>
      <?= bz_table_open(['#', 'Product', ['Units', 'right'], ['Revenue', 'right'], ['Profit', 'right'], ['Margin', 'right']]) ?>
        <?php foreach ($top5 as $i => $p): ?>
        <tr class="<?= bz_tr_class() ?>">
          <td class="<?= bz_td_class('muted') ?>"><?= $i + 1 ?></td>
          <td class="<?= bz_td_class('', 'title') ?>"><?= e($p['name']) ?></td>
          <td class="<?= bz_td_class('right') ?>"><?= number_format((float)$p['total_units_sold'], 0) ?></td>
          <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($p['total_revenue']) ?></td>
          <td class="<?= bz_td_class('right', 'state') ?> <?= bz_sign_class((float)$p['total_gross_profit']) ?>"><?= money($p['total_gross_profit']) ?></td>
          <td class="<?= bz_td_class('right') ?>"><?= number_format((float)$p['margin_pct'], 1) ?>%</td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
      <?php endif; ?>
    <?= bz_card_close() ?>

    <?= bz_card_open(['title' => 'Lowest performers', 'pad' => false]) ?>
      <?php if (empty($lowest5)): ?>
      <?= bz_empty('No eligible products yet.') ?>
      <?php else: ?>
      <?= bz_table_open(['Product', ['Units', 'right'], ['Revenue', 'right'], ['Profit', 'right']]) ?>
        <?php foreach ($lowest5 as $p): ?>
        <tr class="<?= bz_tr_class() ?>">
          <td class="<?= bz_td_class('', 'title') ?>"><?= e($p['name']) ?><?php if ((float)$p['total_units_sold'] == 0): ?><span class="block text-sm font-normal text-warning-fg">No sales in this period</span><?php endif; ?></td>
          <td class="<?= bz_td_class('right') ?>"><?= number_format((float)$p['total_units_sold'], 0) ?></td>
          <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($p['total_revenue']) ?></td>
          <td class="<?= bz_td_class('right', 'state') ?> <?= bz_sign_class((float)$p['total_gross_profit']) ?>"><?= money($p['total_gross_profit']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
      <?php endif; ?>
    <?= bz_card_close() ?>
  </div>

  <?= bz_card_open(['title' => 'Top 10 products by revenue']) ?>
    <div class="relative"><canvas id="chartTop" height="100"></canvas></div>
  <?= bz_card_close() ?>

  <div class="grid grid-cols-1 2xl:grid-cols-2 gap-5">
    <?= bz_card_open(['title' => 'Sales by category', 'pad' => false]) ?>
      <?php if (empty($categories)): ?>
      <?= bz_empty('No sales in this period.') ?>
      <?php else: ?>
      <?= bz_table_open(['Category', ['Revenue', 'right'], ['Profit', 'right'], ['Units', 'right']]) ?>
        <?php foreach ($categories as $c): ?>
        <tr class="<?= bz_tr_class() ?>">
          <td class="<?= bz_td_class('', 'title') ?>"><?= e($c['category']) ?></td>
          <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($c['revenue']) ?></td>
          <td class="<?= bz_td_class('right', 'state') ?> <?= bz_sign_class((float)$c['gross_profit']) ?>"><?= money($c['gross_profit']) ?></td>
          <td class="<?= bz_td_class('right') ?>"><?= number_format((float)$c['units_sold'], 0) ?></td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
      <div class="p-5"><div class="relative"><canvas id="chartCat" height="160"></canvas></div></div>
      <?php endif; ?>
    <?= bz_card_close() ?>

    <?= bz_card_open(['title' => 'Slow movers', 'note' => 'In stock but no sales in this period.', 'pad' => false]) ?>
      <div class="px-5 pb-4">
        <p class="flex items-center gap-1 text-sm text-ink-2">Money tied up in dead stock <?= bz_tip('What you paid for products that are on the shelf but did not sell in this period.') ?></p>
        <p class="text-2xl font-bold text-warning-fg tabular-nums"><?= money($deadValue) ?></p>
      </div>
      <?php if (empty($deadStock)): ?>
      <?= bz_empty('No dead stock in this period.') ?>
      <?php else: ?>
      <?= bz_table_open(['Product', 'Category', ['In stock', 'right'], ['Tied up', 'right']]) ?>
        <?php foreach ($deadStock as $d): ?>
        <tr class="<?= bz_tr_class() ?>">
          <td class="<?= bz_td_class('', 'title') ?>"><?= e($d['name']) ?></td>
          <td class="<?= bz_td_class('muted', 'sub') ?>"><?= e($d['category']) ?></td>
          <td class="<?= bz_td_class('right', 'state') ?>"><?= number_format((float)$d['current_stock'], 0) ?> <?= e($d['unit']) ?></td>
          <td class="<?= bz_td_class('right', 'value') ?> font-semibold text-ink"><?= money($d['tied_up_value']) ?></td>
        </tr>
        <?php endforeach; ?>
      <?= bz_table_close() ?>
      <?php endif; ?>
    <?= bz_card_close() ?>
  </div>
</div>

<script nonce="<?= csp_nonce() ?>">
new Chart(document.getElementById('chartTop'), {
  type: 'bar',
  data: { labels: <?= $chartTopLabels ?>, datasets: [{ label:'Revenue', data: <?= $chartTopData ?>, backgroundColor:'rgba(59,130,246,0.7)', borderRadius:4 }] },
  options: { responsive:true, plugins:{ legend:{ display:false } }, scales:{ y:{ beginAtZero:true, ticks:{ callback:v=>'₦'+v.toLocaleString() } } } }
});
<?php if (!empty($categories)): ?>
new Chart(document.getElementById('chartCat'), {
  type: 'doughnut',
  data: { labels: <?= $chartCatLabels ?>, datasets: [{ data: <?= $chartCatData ?>,
    backgroundColor:['#3b82f6','#10b981','#f59e0b','#ef4444','#8b5cf6','#14b8a6','#ec4899','#64748b'] }] },
  options: { responsive:true, plugins:{ legend:{ position:'bottom' } } }
});
<?php endif; ?>
</script>
