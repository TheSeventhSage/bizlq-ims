<?php
/** VAT report (FR-TAX-05). Enterprise; requires 'financials.view'. */
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();
if (!Tier::isEnterprise()) { Flash::error('Tax reporting is an Enterprise feature.'); redirect('index.php'); }
Permission::require('financials.view');

$from = Sanitize::date($_GET['from'] ?? '') ?: date('Y-m-01');
$to   = Sanitize::date($_GET['to'] ?? '')   ?: date('Y-m-d');
$rep  = TaxModel::vatReport($from, $to);

ob_start(); ?>
<div class="max-w-3xl mx-auto">
  <div class="flex flex-wrap items-center justify-between gap-3 mb-5">
    <div><h1 class="text-lg font-semibold text-slate-900">VAT report</h1><p class="text-sm text-slate-500">Output tax you charged, less input tax you paid.</p></div>
    <a href="<?= BASE_URL ?>/tax_classes.php" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 text-slate-700 rounded-lg text-sm font-semibold">Tax classes</a>
  </div>

  <form method="GET" class="flex flex-wrap gap-2 mb-5">
    <input type="date" name="from" value="<?= e($from) ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <input type="date" name="to" value="<?= e($to) ?>" class="px-3 py-2 border border-slate-300 rounded-lg text-sm">
    <button type="submit" class="px-4 py-2 bg-slate-100 hover:bg-slate-200 rounded-lg text-sm font-medium">Apply Date Range</button>
  </form>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-4">
    <div class="px-4 py-3 border-b border-slate-200 bg-slate-50 text-sm font-semibold text-slate-700">Output tax (on sales)</div>
    <table class="w-full text-sm">
      <tbody class="divide-y divide-slate-100">
        <tr><td class="px-4 py-3 text-slate-600">Sales (net of tax)</td><td class="px-4 py-3 text-right font-mono"><?= money($rep['sales_net']) ?></td></tr>
        <tr><td class="px-4 py-3 text-slate-600">Tax charged on sales</td><td class="px-4 py-3 text-right font-mono"><?= money($rep['output_tax']) ?></td></tr>
        <tr><td class="px-4 py-3 text-slate-600">Less tax on returns<?= $rep['returns_net'] ? ' (' . money($rep['returns_net']) . ' returned)' : '' ?></td><td class="px-4 py-3 text-right font-mono text-red-600">−<?= money($rep['returns_tax']) ?></td></tr>
        <tr class="bg-slate-50 font-semibold"><td class="px-4 py-3">Net output tax</td><td class="px-4 py-3 text-right font-mono"><?= money($rep['net_output_tax']) ?></td></tr>
      </tbody>
    </table>
  </div>

  <div class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden mb-4">
    <div class="px-4 py-3 border-b border-slate-200 bg-slate-50 text-sm font-semibold text-slate-700">Input tax (on goods received)</div>
    <table class="w-full text-sm">
      <tbody class="divide-y divide-slate-100">
        <tr><td class="px-4 py-3 text-slate-600">Purchases received (net)</td><td class="px-4 py-3 text-right font-mono"><?= money($rep['purchases_net']) ?></td></tr>
        <tr class="bg-slate-50 font-semibold"><td class="px-4 py-3">Input tax reclaimable</td><td class="px-4 py-3 text-right font-mono"><?= money($rep['input_tax']) ?></td></tr>
      </tbody>
    </table>
  </div>

  <div class="bg-white rounded-xl border-2 <?= $rep['net_payable'] >= 0 ? 'border-indigo-200' : 'border-green-200' ?> shadow-sm p-5">
    <div class="flex items-center justify-between">
      <div>
        <div class="text-sm font-semibold text-slate-700"><?= $rep['net_payable'] >= 0 ? 'Net VAT payable' : 'Net VAT reclaimable' ?></div>
        <div class="text-xs text-slate-500">Net output tax <?= money($rep['net_output_tax']) ?> − input tax <?= money($rep['input_tax']) ?></div>
      </div>
      <div class="text-2xl font-bold <?= $rep['net_payable'] >= 0 ? 'text-indigo-700' : 'text-green-700' ?>"><?= money(abs($rep['net_payable'])) ?></div>
    </div>
  </div>

  <p class="text-xs text-slate-400 mt-4">Figures cover <?= e($from) ?> to <?= e($to) ?>. Tax is captured on each line at the moment of sale or purchase, so historical rates never re-price.</p>
</div>
<?php
renderView('', ['pageTitle' => 'VAT Report', 'content' => ob_get_clean()]);
