<?php
$fromLbl  = date('j M Y', strtotime($from));
$toLbl    = date('j M Y', strtotime($to));
$dailyLbl = date('j M Y', strtotime($dailyDate));
$tone     = fn($n) => $n >= 0 ? 'text-success-fg' : 'text-danger-fg';
$signed   = fn($n) => '<span class="' . $tone($n) . '">' . money($n) . '</span>';
$dateIn   = fn(string $n, string $v, string $label) => bz_input($n, ['type' => 'date', 'value' => $v, 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);
$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0">' . $dateIn('from', $from, 'From date') . $dateIn('to', $to, 'To date')
    . '<input type="hidden" name="daily" value="' . e($dailyDate) . '"></form>';
$export = bz_button('Export CSV', ['href' => '?from=' . urlencode($from) . '&to=' . urlencode($to) . '&export=1', 'variant' => 'secondary', 'icon' => 'download', 'class' => 'flex-1 sm:flex-none']);
?>
<?= bz_page('Profit and loss', ['subtitle' => $fromLbl . ' to ' . $toLbl]) ?>

<div class="space-y-5">
  <?= bz_card_open(['pad' => false]) ?>
    <?= bz_toolbar($filterForm, $export) ?>
  <?= bz_card_close() ?>

  <section class="grid grid-cols-2 lg:grid-cols-4 gap-4" aria-label="Totals for the period">
    <?= bz_stat([
        'title' => 'Revenue', 'value' => money($pnl['revenue']), 'note' => 'Money from sales',
        'side'  => bz_tip('Everything your sales brought in during this period, before any costs are taken off.'),
    ]) ?>
    <?= bz_stat([
        'title' => 'Cost of goods', 'value' => money($pnl['cogs']), 'note' => 'What the items cost you',
        'side'  => bz_tip('What you paid for the items you sold, at the cost price they had when sold.'),
    ]) ?>
    <?= bz_stat([
        'title' => 'Gross profit', 'value' => $signed($pnl['grossProfit']), 'note' => 'Before expenses',
        'side'  => bz_tip('Revenue minus the cost of goods. It is what is left before you pay running costs.'),
    ]) ?>
    <?= bz_stat([
        'title' => 'Net profit', 'value' => $signed($pnl['netProfit']), 'note' => 'After expenses',
        'side'  => bz_tip('Gross profit minus all your expenses. This is what you actually kept in the period.'),
    ]) ?>
  </section>

  <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-start">
    <?= bz_card_open(['title' => 'How the profit adds up', 'note' => $fromLbl . ' to ' . $toLbl]) ?>
      <ul class="space-y-2 text-base text-ink-2">
        <li>Revenue <?= money($pnl['revenue']) ?> − Cost of goods <?= money($pnl['cogs']) ?> = <span class="font-semibold text-ink">Gross profit <?= money($pnl['grossProfit']) ?></span></li>
        <li>Gross profit <?= money($pnl['grossProfit']) ?> − Expenses <?= money($pnl['totalExpenses']) ?> = <span class="font-semibold text-ink">Net profit <?= money($pnl['netProfit']) ?></span></li>
      </ul>
      <?php if ($pnl['expenses']): ?>
      <p class="mt-5 mb-1 text-base font-semibold text-ink">Expenses</p>
      <?php
      $rows = [];
      foreach ($pnl['expenses'] as $ex) $rows[] = [ExpenseModel::label((string)$ex['category']), money($ex['total'])];
      $rows[] = ['Total expenses', '<span class="font-semibold">' . money($pnl['totalExpenses']) . '</span>'];
      echo bz_kv($rows);
      ?>
      <?php else: ?>
      <p class="mt-5 text-base text-ink-3">No expenses in this period.</p>
      <?php endif; ?>
    <?= bz_card_close() ?>

    <div id="daily-summary" class="scroll-mt-4">
      <?php
      $dailyForm = '<form method="GET" class="flex"><input type="hidden" name="from" value="' . e($from) . '"><input type="hidden" name="to" value="' . e($to) . '">'
          . bz_input('daily', ['type' => 'date', 'value' => $dailyDate, 'max' => date('Y-m-d'), 'aria-label' => 'Day', 'data-autosubmit' => true, 'class' => 'w-44']) . '</form>';
      ?>
      <?= bz_card_open(['title' => 'Daily summary', 'note' => $dailyLbl, 'action' => $dailyForm]) ?>
        <dl class="grid grid-cols-2 gap-4">
          <div>
            <dt class="text-sm text-ink-3">Revenue</dt>
            <dd class="mt-1 text-2xl font-bold text-ink tabular-nums"><?= money($daily['revenue']) ?></dd>
          </div>
          <div>
            <dt class="text-sm text-ink-3">Expenses</dt>
            <dd class="mt-1 text-2xl font-bold text-ink tabular-nums"><?= money($daily['totalExp']) ?></dd>
          </div>
        </dl>

        <p class="mt-5 text-base font-semibold text-ink">Sales (<?= count($daily['sales']) ?>)</p>
        <?php if (empty($daily['sales'])): ?>
        <p class="py-2 text-base text-ink-3">No sales on this date.</p>
        <?php else: ?>
        <ul class="divide-y divide-line">
          <?php foreach ($daily['sales'] as $s): $void = $s['status'] === 'cancelled'; ?>
          <li class="flex items-center justify-between gap-3 min-h-[44px] py-1 text-base">
            <span class="flex items-center gap-2 min-w-0">
              <?php if ($canSales): ?><a class="inline-flex items-center min-h-[44px] font-semibold text-primary-strong hover:underline" href="<?= BASE_URL ?>/sales.php?<?= e(http_build_query(['action' => 'view', 'id' => (int)$s['id'], 'back' => 'financial', 'daily' => $dailyDate, 'from' => $from, 'to' => $to])) ?>">Sale #<?= (int)$s['id'] ?></a><?php else: ?><span class="text-ink-2">Sale #<?= (int)$s['id'] ?></span><?php endif; ?>
              <?php if ($void): ?><?= bz_badge('Voided', 'danger') ?><?php endif; ?>
            </span>
            <span class="tabular-nums <?= $void ? 'line-through text-ink-3' : 'text-ink' ?>"><?= money($s['revenue']) ?></span>
          </li>
          <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <?php if ($daily['expenses']): ?>
        <p class="mt-5 text-base font-semibold text-ink">Expenses</p>
        <?php
        $dRows = [];
        foreach ($daily['expenses'] as $ex) $dRows[] = [ExpenseModel::label((string)$ex['category']), '<span class="tabular-nums">' . money($ex['amount']) . '</span>'];
        echo bz_kv($dRows);
        ?>
        <?php endif; ?>
      <?= bz_card_close() ?>
    </div>
  </div>
</div>
