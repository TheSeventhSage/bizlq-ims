<?php
/**
 * Public marketing landing page - the front door for visitors, wired to sign-in and the
 * registration/pricing flow. Self-contained (no app layout); safe for logged-out users.
 */
require_once __DIR__ . '/../src/bootstrap.php';

$loggedIn = Auth::check();
$trial    = (int)(defined('TRIAL_DAYS') ? TRIAL_DAYS : 14);
$proPrice  = defined('PRO_PLAN_PRICE_NGN') ? PRO_PLAN_PRICE_NGN : 550000;
$entPrice  = defined('ENTERPRISE_PLAN_PRICE_NGN') ? ENTERPRISE_PLAN_PRICE_NGN : 1500000;
$cur      = defined('CURRENCY_SYMBOL') ? CURRENCY_SYMBOL : '₦';

$features = [
  ['M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10', 'Real-time inventory', 'A perpetual, append-only stock ledger keeps on-hand quantities always correct - with cycle counts, low-stock alerts and a full movement history.'],
  ['M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17', 'Fast sales & POS', 'Record sales in seconds, auto-deduct stock, and prevent overselling with concurrency-safe stock locking.'],
  ['M9 17v-2a4 4 0 014-4h4M3 7l9 6 9-6', 'Business-day control', 'Open and close each trading day with opening/closing counts, variance reconciliation and a cash-up at the till.'],
  ['M13 7h8m0 0v8m0-8l-8 8-4-4-6 6', 'Financial clarity', 'Revenue, cost of goods, gross and net profit, expenses and P&L - with exportable reports your accountant will love.'],
  ['M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21', 'Multi-location', 'Grow into many warehouses and stores with per-location stock and transfers - without changing how you work today.'],
  ['M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622', 'Roles & permissions', 'Add your team with granular roles - Owner, Manager, Cashier, Accountant or your own - each seeing only what they should.'],
  ['M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4', 'Purchasing & suppliers', 'Purchase orders, goods-received notes and cost lots for accurate costing as you scale up buying.'],
  ['M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2', 'Insight & forecasting', 'Reorder suggestions, sales velocity and demand trends so you never run out of your best sellers.'],
];

$faqs = [
  ['Do I need a credit card to start?', "No. Every account starts with a {$trial}-day free trial - no card required. You only pay if you choose to continue on Pro."],
  ['Will my data be safe as I grow?', 'Yes. BIZLQ is built as one system that grows from a single shop to a multi-location enterprise. Upgrading is a guided, non-destructive process - nothing is ever re-entered or lost.'],
  ['Can I add my staff?', 'On Enterprise you can add unlimited team members with role-based permissions, so cashiers, managers and accountants each get exactly the access they need.'],
  ['What happens when my trial ends?', 'You can move to Pro to keep full access, or your data stays safely stored until you decide. You are never locked out of your own records.'],
];
?>
<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>BIZLQ - Inventory & sales that grow with your business</title>
  <meta name="description" content="BIZLQ is the all-in-one inventory, sales and financials platform that scales from a single shop to a multi-location enterprise.">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
  <style>[x-cloak]{display:none!important}</style>
  <script src="<?= BASE_URL ?>/assets/js/components.js" defer></script>
  <script src="<?= BASE_URL ?>/assets/vendor/alpine.csp.min.js" defer></script>
</head>
<body class="bg-slate-950 text-slate-200 antialiased">

<!-- Nav -->
<header x-data="{ open:false }" class="sticky top-0 z-50 backdrop-blur bg-slate-950/80 border-b border-white/5">
  <div class="max-w-6xl mx-auto px-5 h-16 flex items-center justify-between">
    <a href="#top" class="flex items-center gap-2">
      <div class="w-8 h-8 bg-blue-600 rounded-lg flex items-center justify-center text-white font-bold">B</div>
      <span class="font-bold text-white text-lg tracking-tight">BIZLQ</span>
    </a>
    <nav class="hidden md:flex items-center gap-8 text-sm">
      <a href="#features" class="text-slate-300 hover:text-white">Features</a>
      <a href="#grow" class="text-slate-300 hover:text-white">How it grows</a>
      <a href="#pricing" class="text-slate-300 hover:text-white">Pricing</a>
      <a href="#faq" class="text-slate-300 hover:text-white">FAQ</a>
    </nav>
    <div class="hidden md:flex items-center gap-3">
      <?php if ($loggedIn): ?>
      <a href="<?= BASE_URL ?>/index.php" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold">Go to dashboard</a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>/login.php" class="text-sm text-slate-300 hover:text-white">Sign in</a>
      <a href="<?= BASE_URL ?>/register.php" class="px-4 py-2 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold">Start free</a>
      <?php endif; ?>
    </div>
    <button @click="open=!open" class="md:hidden p-2 text-slate-300"><svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg></button>
  </div>
  <div x-show="open" x-cloak class="md:hidden border-t border-white/5 px-5 py-4 space-y-3 bg-slate-950">
    <a href="#features" @click="open=false" class="block text-slate-300">Features</a>
    <a href="#grow" @click="open=false" class="block text-slate-300">How it grows</a>
    <a href="#pricing" @click="open=false" class="block text-slate-300">Pricing</a>
    <a href="#faq" @click="open=false" class="block text-slate-300">FAQ</a>
    <div class="flex gap-3 pt-2">
      <a href="<?= BASE_URL ?>/login.php" class="flex-1 text-center px-4 py-2 border border-white/15 rounded-lg text-sm">Sign in</a>
      <a href="<?= BASE_URL ?>/register.php" class="flex-1 text-center px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-semibold">Start free</a>
    </div>
  </div>
</header>

<!-- Hero -->
<section id="top" class="relative overflow-hidden">
  <div class="absolute inset-0 bg-[radial-gradient(60%_50%_at_50%_0%,rgba(37,99,235,0.25),transparent)]"></div>
  <div class="relative max-w-6xl mx-auto px-5 pt-20 pb-16 text-center">
    <span class="inline-flex items-center gap-2 px-3 py-1 rounded-full bg-white/5 border border-white/10 text-xs text-slate-300 mb-6">
      <span class="w-1.5 h-1.5 rounded-full bg-green-400"></span> One system, from first sale to enterprise
    </span>
    <h1 class="text-4xl sm:text-6xl font-bold text-white tracking-tight leading-[1.05]">
      Run your business on<br class="hidden sm:block"> numbers you can trust.
    </h1>
    <p class="mt-6 max-w-2xl mx-auto text-lg text-slate-300">
      BIZLQ is the all-in-one inventory, sales and financials platform for growing businesses -
      accurate stock, effortless daily reconciliation, and clear profit, in one place.
    </p>
    <div class="mt-9 flex flex-col sm:flex-row items-center justify-center gap-3">
      <a href="<?= BASE_URL ?>/register.php" class="w-full sm:w-auto px-7 py-3.5 bg-blue-600 hover:bg-blue-700 text-white rounded-xl font-semibold shadow-lg shadow-blue-600/25">Start your <?= $trial ?>-day free trial</a>
      <a href="#pricing" class="w-full sm:w-auto px-7 py-3.5 bg-white/5 hover:bg-white/10 border border-white/10 text-white rounded-xl font-semibold">See pricing</a>
    </div>
    <p class="mt-4 text-xs text-slate-400">No credit card required · Cancel anytime</p>

    <!-- Stylised product preview -->
    <div class="mt-14 max-w-4xl mx-auto rounded-2xl border border-white/10 bg-slate-900/60 p-3 shadow-2xl">
      <div class="rounded-xl bg-slate-950/80 border border-white/5 p-5">
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
          <?php foreach ([['Revenue today', $cur.'128,400','text-green-400'],['Inventory value',$cur.'2.4M','text-blue-400'],['Gross profit',$cur.'41,900','text-teal-400'],['Low stock','3 items','text-amber-400']] as [$l,$v,$c]): ?>
          <div class="rounded-lg bg-white/5 border border-white/5 p-4 text-left">
            <p class="text-[11px] text-slate-400"><?= $l ?></p>
            <p class="text-lg font-bold <?= $c ?> mt-1"><?= $v ?></p>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="mt-3 h-28 rounded-lg bg-gradient-to-t from-blue-600/20 to-transparent border border-white/5 flex items-end gap-1.5 p-3">
          <?php foreach ([40,65,50,80,60,90,75,95,70,88] as $h): ?><div class="flex-1 rounded-t bg-blue-500/70" style="height: <?= $h ?>%"></div><?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Stats -->
<section class="border-y border-white/5 bg-white/[0.02]">
  <div class="max-w-6xl mx-auto px-5 py-10 grid grid-cols-2 md:grid-cols-4 gap-6 text-center">
    <?php foreach ([['100%','stock accuracy, always'],['<code>2 min</code>','to close a trading day'],['4','built-in team roles'],['∞','locations as you grow']] as [$n,$l]): ?>
    <div><div class="text-3xl font-bold text-white"><?= $n ?></div><div class="text-sm text-slate-400 mt-1"><?= $l ?></div></div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Features -->
<section id="features" class="max-w-6xl mx-auto px-5 py-20">
  <div class="text-center max-w-2xl mx-auto mb-12">
    <h2 class="text-3xl sm:text-4xl font-bold text-white">Everything you need to sell and stock</h2>
    <p class="mt-3 text-slate-400">Powerful on day one for a single shop - and ready for the day you become an enterprise.</p>
  </div>
  <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
    <?php foreach ($features as [$icon,$title,$desc]): ?>
    <div class="rounded-2xl border border-white/10 bg-white/[0.03] p-5 hover:bg-white/[0.06] transition-colors">
      <div class="w-10 h-10 rounded-lg bg-blue-600/15 text-blue-400 flex items-center justify-center mb-4">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $icon ?>"/></svg>
      </div>
      <h3 class="font-semibold text-white"><?= e($title) ?></h3>
      <p class="text-sm text-slate-400 mt-1.5 leading-relaxed"><?= e($desc) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Grow with you (tier model) -->
<section id="grow" class="border-y border-white/5 bg-gradient-to-b from-white/[0.02] to-transparent">
  <div class="max-w-6xl mx-auto px-5 py-20 grid lg:grid-cols-2 gap-12 items-center">
    <div>
      <span class="text-xs font-semibold text-indigo-400 uppercase tracking-wider">Built to scale</span>
      <h2 class="text-3xl sm:text-4xl font-bold text-white mt-3">Start as a shop. Become an enterprise. Same system.</h2>
      <p class="mt-4 text-slate-300">Most tools force you to rip-and-replace when you grow. BIZLQ doesn't. When you're ready, a guided upgrade turns on multi-location, purchasing, team roles, invoicing and more - <span class="text-white font-medium">carrying all your data over, nothing re-entered</span>.</p>
      <ul class="mt-6 space-y-3">
        <?php foreach (['Your catalogue, stock and history come with you','Turn on only what you need, when you need it','Reversible - your setup is never deleted'] as $li): ?>
        <li class="flex items-start gap-3 text-slate-300"><svg class="w-5 h-5 text-green-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($li) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div class="grid grid-cols-2 gap-4">
      <div class="rounded-2xl border border-white/10 bg-slate-900/60 p-6">
        <div class="text-xs font-semibold text-slate-400 uppercase">SMB</div>
        <div class="text-white font-bold text-lg mt-1">Single shop</div>
        <ul class="mt-4 space-y-2 text-sm text-slate-400">
          <li>Inventory & sales</li><li>Business-day & cash-up</li><li>Financials & reports</li>
        </ul>
      </div>
      <div class="rounded-2xl border border-indigo-500/30 bg-indigo-600/10 p-6 relative">
        <div class="absolute -top-2.5 right-4 px-2 py-0.5 rounded bg-indigo-500 text-white text-[10px] font-bold">GROW</div>
        <div class="text-xs font-semibold text-indigo-300 uppercase">Enterprise</div>
        <div class="text-white font-bold text-lg mt-1">Multi-location</div>
        <ul class="mt-4 space-y-2 text-sm text-slate-300">
          <li>+ Locations & transfers</li><li>+ Team roles & permissions</li><li>+ Purchasing & invoicing</li>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- How it works -->
<section class="max-w-6xl mx-auto px-5 py-20">
  <div class="text-center mb-12"><h2 class="text-3xl sm:text-4xl font-bold text-white">Live in minutes</h2></div>
  <div class="grid md:grid-cols-3 gap-5">
    <?php foreach ([['1','Create your account',"Sign up free and add your products and prices - import or enter them in minutes."],['2','Sell & track',"Record sales and expenses; stock updates itself and your profit is always up to date."],['3','Close the day',"Reconcile stock and cash at close, and see exactly how the day went."]] as [$n,$t,$d]): ?>
    <div class="rounded-2xl border border-white/10 bg-white/[0.03] p-6">
      <div class="w-9 h-9 rounded-full bg-blue-600 text-white font-bold flex items-center justify-center"><?= $n ?></div>
      <h3 class="font-semibold text-white mt-4"><?= e($t) ?></h3>
      <p class="text-sm text-slate-400 mt-1.5"><?= e($d) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Pricing -->
<section id="pricing" class="border-y border-white/5 bg-white/[0.02]">
  <div class="max-w-6xl mx-auto px-5 py-20">
    <div class="text-center max-w-2xl mx-auto mb-12">
      <h2 class="text-3xl sm:text-4xl font-bold text-white">Simple pricing that grows with you</h2>
      <p class="mt-3 text-slate-400">Start free for <?= $trial ?> days. Upgrade only when you're ready.</p>
    </div>
    <div class="grid md:grid-cols-3 gap-5 items-start">
      <!-- Free -->
      <div class="rounded-2xl border border-white/10 bg-slate-900/50 p-7">
        <h3 class="text-white font-bold text-lg">Free trial</h3>
        <p class="text-slate-400 text-sm mt-1">Everything to get started.</p>
        <div class="mt-5"><span class="text-4xl font-bold text-white"><?= $cur ?>0</span><span class="text-slate-400 text-sm">/ <?= $trial ?> days</span></div>
        <a href="<?= BASE_URL ?>/register.php" class="mt-5 block text-center px-4 py-2.5 bg-white/10 hover:bg-white/15 text-white rounded-lg text-sm font-semibold">Start free</a>
        <ul class="mt-6 space-y-2.5 text-sm text-slate-300">
          <?php foreach (['Inventory & sales','Business-day & cash-up','Financial reports','1 user'] as $f): ?>
          <li class="flex gap-2"><svg class="w-4 h-4 text-green-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <!-- Pro (highlighted) -->
      <div class="rounded-2xl border-2 border-blue-500 bg-blue-600/10 p-7 relative shadow-xl shadow-blue-600/10">
        <div class="absolute -top-3 left-1/2 -translate-x-1/2 px-3 py-0.5 rounded-full bg-blue-500 text-white text-xs font-bold">Most popular</div>
        <h3 class="text-white font-bold text-lg">Pro</h3>
        <p class="text-slate-400 text-sm mt-1">For established, growing businesses.</p>
        <div class="mt-5"><span class="text-4xl font-bold text-white"><?= $cur ?><?= number_format($proPrice, 0) ?></span><span class="text-slate-400 text-sm">/ year</span></div>
        <a href="<?= BASE_URL ?>/register.php" class="mt-5 block text-center px-4 py-2.5 bg-blue-600 hover:bg-blue-700 text-white rounded-lg text-sm font-semibold">Start free, upgrade later</a>
        <ul class="mt-6 space-y-2.5 text-sm text-slate-300">
          <?php foreach (['Everything in Free','Advanced analytics & forecasting','Product lifecycle insights','Priority support'] as $f): ?>
          <li class="flex gap-2"><svg class="w-4 h-4 text-blue-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <!-- Enterprise -->
      <div class="rounded-2xl border border-indigo-500/30 bg-indigo-600/5 p-7">
        <h3 class="text-white font-bold text-lg">Enterprise</h3>
        <p class="text-slate-400 text-sm mt-1">Multi-location operations & teams.</p>
        <div class="mt-5"><span class="text-4xl font-bold text-white"><?= $cur ?><?= number_format($entPrice, 0) ?></span><span class="text-slate-400 text-sm">/ year</span></div>
        <a href="<?= BASE_URL ?>/register.php" class="mt-5 block text-center px-4 py-2.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-sm font-semibold">Start free, upgrade later</a>
        <ul class="mt-6 space-y-2.5 text-sm text-slate-300">
          <?php foreach (['Everything in Pro','Multi-location & transfers','Team roles & permissions','Purchasing, suppliers & invoicing'] as $f): ?>
          <li class="flex gap-2"><svg class="w-4 h-4 text-indigo-400 flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- Quote -->
<section class="max-w-3xl mx-auto px-5 py-20 text-center">
  <svg class="w-10 h-10 text-blue-500/40 mx-auto mb-5" fill="currentColor" viewBox="0 0 24 24"><path d="M7.17 6A5.17 5.17 0 002 11.17V18h6.83v-6.83H5.5A1.67 1.67 0 017.17 9.5V6zm9 0A5.17 5.17 0 0011 11.17V18h6.83v-6.83H14.5A1.67 1.67 0 0116.17 9.5V6z"/></svg>
  <p class="text-xl sm:text-2xl text-white font-medium leading-relaxed">"For the first time, my stock figures match reality - and closing the shop each night takes minutes, not hours."</p>
  <p class="mt-5 text-slate-400 text-sm">A BIZLQ business owner</p>
</section>

<!-- FAQ -->
<section id="faq" class="border-t border-white/5 bg-white/[0.02]">
  <div class="max-w-3xl mx-auto px-5 py-20">
    <h2 class="text-3xl sm:text-4xl font-bold text-white text-center mb-10">Questions, answered</h2>
    <div class="space-y-3">
      <?php foreach ($faqs as $i => [$q,$a]): ?>
      <div x-data="{ open: <?= $i === 0 ? 'true' : 'false' ?> }" class="rounded-xl border border-white/10 bg-slate-900/40 overflow-hidden">
        <button @click="open=!open" class="w-full flex items-center justify-between gap-4 px-5 py-4 text-left">
          <span class="font-medium text-white"><?= e($q) ?></span>
          <svg class="w-5 h-5 text-slate-400 flex-shrink-0 transition-transform" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
        </button>
        <div x-show="open" x-cloak class="px-5 pb-4 text-sm text-slate-400 leading-relaxed"><?= e($a) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- CTA band -->
<section class="max-w-6xl mx-auto px-5 py-20">
  <div class="rounded-3xl bg-gradient-to-r from-blue-600 to-indigo-600 p-10 sm:p-14 text-center">
    <h2 class="text-3xl sm:text-4xl font-bold text-white">Ready to see your real numbers?</h2>
    <p class="mt-3 text-blue-100 max-w-xl mx-auto">Join the businesses running smarter on BIZLQ. Free for <?= $trial ?> days - no card required.</p>
    <a href="<?= BASE_URL ?>/register.php" class="inline-block mt-7 px-8 py-3.5 bg-white text-blue-700 rounded-xl font-bold hover:bg-blue-50">Start your free trial</a>
  </div>
</section>

<!-- Footer -->
<footer class="border-t border-white/5">
  <div class="max-w-6xl mx-auto px-5 py-10 flex flex-col sm:flex-row items-center justify-between gap-4">
    <div class="flex items-center gap-2">
      <div class="w-7 h-7 bg-blue-600 rounded-lg flex items-center justify-center text-white text-sm font-bold">B</div>
      <span class="font-bold text-white">BIZLQ</span>
      <span class="text-slate-500 text-sm">· Inventory made trustworthy</span>
    </div>
    <div class="flex items-center gap-6 text-sm text-slate-400">
      <a href="#features" class="hover:text-white">Features</a>
      <a href="#pricing" class="hover:text-white">Pricing</a>
      <a href="<?= BASE_URL ?>/login.php" class="hover:text-white">Sign in</a>
      <a href="<?= BASE_URL ?>/register.php" class="hover:text-white">Get started</a>
    </div>
  </div>
  <div class="text-center text-xs text-slate-600 pb-8">&copy; <?= date('Y') ?> BIZLQ. All rights reserved.</div>
</footer>

</body>
</html>
