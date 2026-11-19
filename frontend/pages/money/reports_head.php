<?php
$range = '&from=' . urlencode($from) . '&to=' . urlencode($to);
$tabs  = [];
foreach (['inventory' => 'Inventory', 'sales' => 'Sales', 'expenses' => 'Expenses', 'movements' => 'Stock changes', 'reconciliation' => 'Stock count'] as $key => $label) {
    $tabs[$key] = [$label, BASE_URL . '/reports.php?report=' . $key . $range];
}
$isCount   = $report === 'reconciliation';
$exportUrl = BASE_URL . '/reports.php?report=' . urlencode($report) . $range . (isset($reconcDate) ? '&date=' . urlencode($reconcDate) : '') . '&export=1';
$dateIn    = fn(string $n, string $v, string $label) => bz_input($n, ['type' => 'date', 'value' => $v, 'aria-label' => $label, 'data-autosubmit' => true, 'class' => 'w-[calc(50%-0.375rem)] sm:w-44']);
$filterForm = '<form method="GET" class="flex flex-1 flex-wrap items-center gap-3 min-w-0"><input type="hidden" name="report" value="' . e($report) . '">'
    . ($isCount ? $dateIn('date', $reconcDate ?? date('Y-m-d'), 'Date') : $dateIn('from', $from, 'From date') . $dateIn('to', $to, 'To date'))
    . '</form>';
$exportBtn = bz_button('Export', ['href' => $exportUrl, 'variant' => 'secondary', 'icon' => 'download', 'class' => 'flex-1 sm:flex-none']);
?>
<?= bz_card_open(['pad' => false, 'class' => 'mb-5']) ?>
  <?= bz_tabs($tabs, $report) ?>
  <?= bz_toolbar($filterForm, $exportBtn) ?>
<?= bz_card_close() ?>
