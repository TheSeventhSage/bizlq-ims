<?php
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/Views/view_helper.php';
Auth::require();

$planRow  = Tenant::plan();
$level    = Plan::level(); // 'free' | 'pro' | 'enterprise'
$proPrice = defined('PRO_PLAN_PRICE_NGN') ? PRO_PLAN_PRICE_NGN : 550000;
$entPrice = defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000;

$proFeatures = [
    'Everything to run a single shop end-to-end',
    'Advanced analytics & forecasting',
    'Product lifecycle & stock-out projection',
    'Priority support',
];
$entFeatures = [
    'Everything in Pro, plus:',
    'Multiple locations & stock transfers',
    'Team members with roles & permissions',
    'Purchasing, suppliers & invoicing',
];

/** A plan card's action button, based on the tenant's current level. */
function planButton(string $card, string $level, string $color): string
{
    $rank = ['free' => 0, 'pro' => 1, 'enterprise' => 2];
    $cardRank = $rank[$card]; $curRank = $rank[$level];
    if ($curRank > $cardRank) {
        return '<div class="w-full py-3 text-center bg-slate-100 text-slate-400 font-semibold rounded-lg text-sm">Included in your plan</div>';
    }
    $label = $curRank === $cardRank ? 'Renew — Pay with Paystack' : 'Choose ' . ucfirst($card) . ' — Pay with Paystack';
    return '<form method="POST" action="' . BASE_URL . '/payments/initiate.php">'
         . CSRF::field()
         . '<input type="hidden" name="plan" value="' . $card . '">'
         . '<button type="submit" class="w-full py-3 ' . $color . ' text-white font-semibold rounded-lg text-sm">' . $label . '</button>'
         . '</form>';
}

ob_start(); ?>
<div class="max-w-4xl mx-auto">
  <div class="text-center mb-8">
    <h1 class="text-2xl font-bold text-slate-900">Choose your plan</h1>
    <p class="text-sm text-slate-500 mt-1">
      <?php if ($level === 'enterprise'): ?>You're on <strong>Enterprise</strong><?php elseif ($level === 'pro'): ?>You're on <strong>Pro</strong> — grow into Enterprise any time<?php else: ?>Start with Pro, or go straight to Enterprise<?php endif; ?>.
      <?php if (!empty($planRow['plan_expires_at']) && $level !== 'free'): ?>
        Active until <?= e(date('d M Y', strtotime($planRow['plan_expires_at']))) ?>.
      <?php endif; ?>
    </p>
  </div>

  <div class="grid md:grid-cols-2 gap-5 items-start">
    <!-- Pro -->
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
      <div class="bg-gradient-to-r from-amber-500 to-amber-600 px-7 py-6 text-white">
        <p class="text-sm font-medium opacity-90">Pro</p>
        <div class="flex items-baseline gap-2 mt-1"><span class="text-3xl font-bold"><?= CURRENCY_SYMBOL ?><?= number_format($proPrice, 0) ?></span><span class="text-sm opacity-90">/ year</span></div>
        <p class="text-xs opacity-90 mt-1">The complete single-shop system.</p>
      </div>
      <div class="px-7 py-6">
        <ul class="space-y-2.5 mb-6">
          <?php foreach ($proFeatures as $f): ?>
          <li class="flex items-start gap-2.5 text-sm text-slate-600"><svg class="w-5 h-5 text-green-500 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
        <?= planButton('pro', $level, 'bg-amber-500 hover:bg-amber-600') ?>
      </div>
    </div>

    <!-- Enterprise -->
    <div class="bg-white rounded-2xl border-2 border-indigo-500 shadow-sm overflow-hidden">
      <div class="bg-gradient-to-r from-indigo-600 to-indigo-700 px-7 py-6 text-white">
        <p class="text-sm font-medium opacity-90">Enterprise</p>
        <div class="flex items-baseline gap-2 mt-1"><span class="text-3xl font-bold"><?= CURRENCY_SYMBOL ?><?= number_format($entPrice, 0) ?></span><span class="text-sm opacity-90">/ year</span></div>
        <p class="text-xs opacity-90 mt-1">For multi-location operations & teams.</p>
      </div>
      <div class="px-7 py-6">
        <ul class="space-y-2.5 mb-6">
          <?php foreach ($entFeatures as $i => $f): ?>
          <li class="flex items-start gap-2.5 text-sm <?= $i === 0 ? 'text-slate-400 font-medium' : 'text-slate-600' ?>">
            <?php if ($i > 0): ?><svg class="w-5 h-5 text-indigo-500 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?php else: ?><span class="w-5"></span><?php endif; ?>
            <?= e($f) ?>
          </li>
          <?php endforeach; ?>
        </ul>
        <?= planButton('enterprise', $level, 'bg-indigo-600 hover:bg-indigo-700') ?>
        <?php if ($level === 'enterprise' && !Tier::isEnterprise()): ?>
        <a href="<?= BASE_URL ?>/upgrade_enterprise.php" class="mt-3 block text-center text-sm font-semibold text-indigo-600 hover:text-indigo-700">Finish setting up Enterprise →</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <p class="text-center text-xs text-slate-400 mt-6">Secure payment via Paystack. Card details are never handled by BIZLQ.</p>
</div>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => 'Plans', 'content' => $content]);
