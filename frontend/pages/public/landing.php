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
<body class="bg-canvas text-ink font-sans antialiased">

<!-- Nav -->
<header x-data="{ open:false }" class="sticky top-0 z-50 bg-surface border-b border-line">
  <div class="max-w-6xl mx-auto px-5 h-16 flex items-center justify-between">
    <a href="#top" class="flex items-center gap-2 h-11">
      <div class="w-8 h-8 bg-primary rounded-lg flex items-center justify-center text-primary-fg text-base font-bold">B</div>
      <span class="font-bold text-ink text-base">BIZLQ</span>
    </a>
    <nav class="hidden md:flex items-center gap-6 text-sm">
      <a href="#features" class="inline-flex items-center h-11 px-2 text-ink-2 hover:text-ink">Features</a>
      <a href="#grow" class="inline-flex items-center h-11 px-2 text-ink-2 hover:text-ink">How it grows</a>
      <a href="#pricing" class="inline-flex items-center h-11 px-2 text-ink-2 hover:text-ink">Pricing</a>
      <a href="#faq" class="inline-flex items-center h-11 px-2 text-ink-2 hover:text-ink">FAQ</a>
    </nav>
    <div class="hidden md:flex items-center gap-3">
      <?php if ($loggedIn): ?>
      <a href="<?= BASE_URL ?>/index.php" class="inline-flex items-center justify-center h-11 px-4 bg-primary hover:bg-primary-strong text-primary-fg rounded-lg text-sm font-semibold">Go to dashboard</a>
      <?php else: ?>
      <a href="<?= BASE_URL ?>/login.php" class="inline-flex items-center h-11 px-3 text-sm text-ink-2 hover:text-ink">Sign in</a>
      <a href="<?= BASE_URL ?>/register.php" class="inline-flex items-center justify-center h-11 px-4 bg-primary hover:bg-primary-strong text-primary-fg rounded-lg text-sm font-semibold">Start free</a>
      <?php endif; ?>
    </div>
    <button @click="open=!open" class="md:hidden inline-flex items-center justify-center w-11 h-11 text-ink-2" aria-label="Menu"><svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M4 6h16M4 12h16M4 18h16"/></svg></button>
  </div>
  <div x-show="open" x-cloak class="md:hidden border-t border-line px-5 py-4 space-y-1 bg-surface text-base">
    <a href="#features" @click="open=false" class="flex items-center h-11 text-ink-2">Features</a>
    <a href="#grow" @click="open=false" class="flex items-center h-11 text-ink-2">How it grows</a>
    <a href="#pricing" @click="open=false" class="flex items-center h-11 text-ink-2">Pricing</a>
    <a href="#faq" @click="open=false" class="flex items-center h-11 text-ink-2">FAQ</a>
    <div class="flex gap-3 pt-2">
      <a href="<?= BASE_URL ?>/login.php" class="flex-1 inline-flex items-center justify-center h-11 px-4 border border-line-2 bg-surface text-ink rounded-lg text-sm font-semibold">Sign in</a>
      <a href="<?= BASE_URL ?>/register.php" class="flex-1 inline-flex items-center justify-center h-11 px-4 bg-primary text-primary-fg rounded-lg text-sm font-semibold">Start free</a>
    </div>
  </div>
</header>

<!-- Hero -->
<section id="top" class="relative overflow-hidden bg-gradient-to-b from-primary-soft to-canvas">
  <div class="relative max-w-6xl mx-auto px-5 pt-20 pb-16 text-center">
    <span class="inline-flex items-center gap-2 px-3 py-1 rounded-md bg-surface border border-line text-sm text-ink-2 mb-6">
      <span class="w-1.5 h-1.5 rounded-sm bg-success"></span> One system, from first sale to enterprise
    </span>
    <h1 class="text-4xl font-bold text-ink leading-tight">
      Run your business on<br class="hidden sm:block"> numbers you can trust.
    </h1>
    <p class="mt-6 max-w-2xl mx-auto text-base text-ink-2 leading-relaxed">
      BIZLQ is the all-in-one inventory, sales and financials platform for growing businesses -
      accurate stock, effortless daily reconciliation, and clear profit, in one place.
    </p>
    <div class="mt-9 flex flex-col sm:flex-row items-center justify-center gap-3">
      <a href="<?= BASE_URL ?>/register.php" class="w-full sm:w-auto inline-flex items-center justify-center h-12 px-7 bg-primary hover:bg-primary-strong text-primary-fg rounded-lg text-base font-semibold shadow-md">Start your <?= $trial ?>-day free trial</a>
      <a href="#pricing" class="w-full sm:w-auto inline-flex items-center justify-center h-12 px-7 bg-surface hover:bg-surface-2 border border-line-2 text-ink rounded-lg text-base font-semibold">See pricing</a>
    </div>
    <p class="mt-4 text-sm text-ink-2">No credit card required · Cancel anytime</p>

    <!-- Stylised product preview -->
    <div class="mt-14 max-w-4xl mx-auto rounded-2xl border border-line bg-surface-2 p-3 shadow-lg">
      <div class="rounded-lg bg-surface border border-line p-5">
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
          <?php foreach ([['Revenue today', $cur.'128,400','text-success-fg'],['Inventory value',$cur.'2.4M','text-info-fg'],['Gross profit',$cur.'41,900','text-primary-strong'],['Low stock','3 items','text-warning-fg']] as [$l,$v,$c]): ?>
          <div class="rounded-lg bg-surface-2 border border-line p-4 text-left">
            <p class="text-sm text-ink-2"><?= $l ?></p>
            <p class="text-base font-bold <?= $c ?> mt-1"><?= $v ?></p>
          </div>
          <?php endforeach; ?>
        </div>
        <div class="mt-3 h-28 rounded-lg bg-gradient-to-t from-primary-soft to-surface border border-line flex items-end gap-1.5 p-3">
          <?php foreach (['h-[40%]','h-[65%]','h-[50%]','h-[80%]','h-[60%]','h-[90%]','h-[75%]','h-[95%]','h-[70%]','h-[88%]'] as $h): ?><div class="flex-1 rounded-t bg-primary <?= $h ?>"></div><?php endforeach; ?>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- Stats -->
<section class="border-y border-line bg-surface">
  <div class="max-w-6xl mx-auto px-5 py-10 grid grid-cols-2 md:grid-cols-4 gap-6 text-center">
    <?php foreach ([['100%','stock accuracy, always'],['2 min','to close a trading day'],['4','built-in team roles'],['∞','locations as you grow']] as [$n,$l]): ?>
    <div><div class="text-2xl font-bold text-ink"><?= $n ?></div><div class="text-sm text-ink-2 mt-1"><?= $l ?></div></div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Features -->
<section id="features" class="max-w-6xl mx-auto px-5 py-20">
  <div class="text-center max-w-2xl mx-auto mb-12">
    <h2 class="text-2xl font-bold text-ink">Everything you need to sell and stock</h2>
    <p class="mt-3 text-base text-ink-2">Powerful on day one for a single shop - and ready for the day you become an enterprise.</p>
  </div>
  <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
    <?php foreach ($features as [$icon,$title,$desc]): ?>
    <div class="rounded-2xl border border-line bg-surface p-5 hover:bg-surface-2 transition-colors">
      <div class="w-10 h-10 rounded-lg bg-primary-soft text-primary-strong flex items-center justify-center mb-4">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $icon ?>"/></svg>
      </div>
      <h3 class="text-base font-semibold text-ink"><?= e($title) ?></h3>
      <p class="text-sm text-ink-2 mt-1.5 leading-relaxed"><?= e($desc) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Grow with you (tier model) -->
<section id="grow" class="border-y border-line bg-surface">
  <div class="max-w-6xl mx-auto px-5 py-20 grid lg:grid-cols-2 gap-12 items-center">
    <div>
      <span class="text-sm font-semibold text-primary-strong">Built to scale</span>
      <h2 class="text-2xl font-bold text-ink mt-3">Start as a shop. Become an enterprise. Same system.</h2>
      <p class="mt-4 text-base text-ink-2 leading-relaxed">Most tools force you to rip-and-replace when you grow. BIZLQ doesn't. When you're ready, a guided upgrade turns on multi-location, purchasing, team roles, invoicing and more - <span class="text-ink font-medium">carrying all your data over, nothing re-entered</span>.</p>
      <ul class="mt-6 space-y-3">
        <?php foreach (['Your catalogue, stock and history come with you','Turn on only what you need, when you need it','Reversible - your setup is never deleted'] as $li): ?>
        <li class="flex items-start gap-3 text-base text-ink-2"><svg class="w-5 h-5 text-success-fg flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($li) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>
    <div class="grid grid-cols-2 gap-4">
      <div class="rounded-2xl border border-line bg-surface-2 p-6">
        <div class="text-sm font-semibold text-ink-2">SMB</div>
        <div class="text-ink font-bold text-base mt-1">Single shop</div>
        <ul class="mt-4 space-y-2 text-sm text-ink-2">
          <li>Inventory & sales</li><li>Business-day & cash-up</li><li>Financials & reports</li>
        </ul>
      </div>
      <div class="rounded-2xl border border-primary-border bg-primary-soft p-6 relative">
        <div class="absolute -top-3 right-4 px-2 py-0.5 rounded-md bg-primary text-primary-fg text-sm font-bold">Grow</div>
        <div class="text-sm font-semibold text-primary-strong">Enterprise</div>
        <div class="text-ink font-bold text-base mt-1">Multi-location</div>
        <ul class="mt-4 space-y-2 text-sm text-ink-2">
          <li>+ Locations & transfers</li><li>+ Team roles & permissions</li><li>+ Purchasing & invoicing</li>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- How it works -->
<section class="max-w-6xl mx-auto px-5 py-20">
  <div class="text-center mb-12"><h2 class="text-2xl font-bold text-ink">Live in minutes</h2></div>
  <div class="grid md:grid-cols-3 gap-5">
    <?php foreach ([['1','Create your account',"Sign up free and add your products and prices - import or enter them in minutes."],['2','Sell & track',"Record sales and expenses; stock updates itself and your profit is always up to date."],['3','Close the day',"Reconcile stock and cash at close, and see exactly how the day went."]] as [$n,$t,$d]): ?>
    <div class="rounded-2xl border border-line bg-surface p-6">
      <div class="w-9 h-9 rounded-lg bg-primary text-primary-fg text-base font-bold flex items-center justify-center"><?= $n ?></div>
      <h3 class="text-base font-semibold text-ink mt-4"><?= e($t) ?></h3>
      <p class="text-sm text-ink-2 mt-1.5 leading-relaxed"><?= e($d) ?></p>
    </div>
    <?php endforeach; ?>
  </div>
</section>

<!-- Pricing -->
<section id="pricing" class="border-y border-line bg-surface">
  <div class="max-w-6xl mx-auto px-5 py-20">
    <div class="text-center max-w-2xl mx-auto mb-12">
      <h2 class="text-2xl font-bold text-ink">Simple pricing that grows with you</h2>
      <p class="mt-3 text-base text-ink-2">Start free for <?= $trial ?> days. Upgrade only when you're ready.</p>
    </div>
    <div class="grid md:grid-cols-3 gap-5 items-start">
      <!-- Free -->
      <div class="rounded-2xl border border-line bg-surface-2 p-7">
        <h3 class="text-ink font-bold text-base">Free trial</h3>
        <p class="text-ink-2 text-sm mt-1">Everything to get started.</p>
        <div class="mt-5"><span class="text-2xl font-bold text-ink"><?= $cur ?>0</span> <span class="text-ink-2 text-sm">/ <?= $trial ?> days</span></div>
        <a href="<?= BASE_URL ?>/register.php" class="mt-5 flex items-center justify-center h-11 px-4 bg-surface hover:bg-surface-3 border border-line-2 text-ink rounded-lg text-sm font-semibold">Start free</a>
        <ul class="mt-6 space-y-2.5 text-sm text-ink-2">
          <?php foreach (['Inventory & sales','Business-day & cash-up','Financial reports','1 user'] as $f): ?>
          <li class="flex gap-2"><svg class="w-4 h-4 text-success-fg flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <!-- Pro (highlighted) -->
      <div class="rounded-2xl border-2 border-primary bg-primary-soft p-7 relative shadow-md">
        <div class="absolute -top-3 left-1/2 -translate-x-1/2 px-3 py-0.5 rounded-md bg-primary text-primary-fg text-sm font-bold">Most popular</div>
        <h3 class="text-ink font-bold text-base">Pro</h3>
        <p class="text-ink-2 text-sm mt-1">For established, growing businesses.</p>
        <div class="mt-5"><span class="text-2xl font-bold text-ink"><?= $cur ?><?= number_format($proPrice, 0) ?></span> <span class="text-ink-2 text-sm">/ year</span></div>
        <a href="<?= BASE_URL ?>/register.php" class="mt-5 flex items-center justify-center h-11 px-4 bg-primary hover:bg-primary-strong text-primary-fg rounded-lg text-sm font-semibold">Start free, upgrade later</a>
        <ul class="mt-6 space-y-2.5 text-sm text-ink-2">
          <?php foreach (['Everything in Free','Advanced analytics & forecasting','Product lifecycle insights','Priority support'] as $f): ?>
          <li class="flex gap-2"><svg class="w-4 h-4 text-primary-strong flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <!-- Enterprise -->
      <div class="rounded-2xl border border-line bg-surface-2 p-7">
        <h3 class="text-ink font-bold text-base">Enterprise</h3>
        <p class="text-ink-2 text-sm mt-1">Multi-location operations & teams.</p>
        <div class="mt-5"><span class="text-2xl font-bold text-ink"><?= $cur ?><?= number_format($entPrice, 0) ?></span> <span class="text-ink-2 text-sm">/ year</span></div>
        <a href="<?= BASE_URL ?>/register.php" class="mt-5 flex items-center justify-center h-11 px-4 bg-surface hover:bg-surface-3 border border-line-2 text-ink rounded-lg text-sm font-semibold">Start free, upgrade later</a>
        <ul class="mt-6 space-y-2.5 text-sm text-ink-2">
          <?php foreach (['Everything in Pro','Multi-location & transfers','Team roles & permissions','Purchasing, suppliers & invoicing'] as $f): ?>
          <li class="flex gap-2"><svg class="w-4 h-4 text-success-fg flex-shrink-0 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg><?= e($f) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
    </div>
  </div>
</section>

<!-- Quote -->
<section class="max-w-3xl mx-auto px-5 py-20 text-center">
  <svg class="w-10 h-10 text-primary mx-auto mb-5" fill="currentColor" viewBox="0 0 24 24"><path d="M7.17 6A5.17 5.17 0 002 11.17V18h6.83v-6.83H5.5A1.67 1.67 0 017.17 9.5V6zm9 0A5.17 5.17 0 0011 11.17V18h6.83v-6.83H14.5A1.67 1.67 0 0116.17 9.5V6z"/></svg>
  <p class="text-2xl text-ink font-medium leading-relaxed">"For the first time, my stock figures match reality - and closing the shop each night takes minutes, not hours."</p>
  <p class="mt-5 text-ink-2 text-sm">A BIZLQ business owner</p>
</section>

<!-- FAQ -->
<section id="faq" class="border-t border-line bg-surface">
  <div class="max-w-3xl mx-auto px-5 py-20">
    <h2 class="text-2xl font-bold text-ink text-center mb-10">Questions, answered</h2>
    <div class="space-y-3">
      <?php foreach ($faqs as $i => [$q,$a]): ?>
      <div x-data="{ open: <?= $i === 0 ? 'true' : 'false' ?> }" class="rounded-2xl border border-line bg-canvas overflow-hidden">
        <button @click="open=!open" class="w-full min-h-11 flex items-center justify-between gap-4 px-5 py-4 text-left">
          <span class="text-base font-medium text-ink"><?= e($q) ?></span>
          <svg class="w-5 h-5 text-ink-2 flex-shrink-0 transition-transform" :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/></svg>
        </button>
        <div x-show="open" x-cloak class="px-5 pb-4 text-sm text-ink-2 leading-relaxed"><?= e($a) ?></div>
      </div>
      <?php endforeach; ?>
    </div>
  </div>
</section>

<!-- CTA band -->
<section class="max-w-6xl mx-auto px-5 py-20">
  <div class="rounded-2xl bg-shell p-10 sm:p-14 text-center">
    <h2 class="text-2xl font-bold text-shell-fg">Ready to see your real numbers?</h2>
    <p class="mt-3 text-base text-shell-muted max-w-xl mx-auto">Join the businesses running smarter on BIZLQ. Free for <?= $trial ?> days - no card required.</p>
    <a href="<?= BASE_URL ?>/register.php" class="inline-flex items-center justify-center h-12 mt-7 px-8 bg-primary hover:bg-primary-strong text-primary-fg rounded-lg text-base font-bold">Start your free trial</a>
  </div>
</section>

<!-- Footer -->
<footer class="border-t border-line">
  <div class="max-w-6xl mx-auto px-5 py-10 flex flex-col sm:flex-row items-center justify-between gap-4">
    <div class="flex items-center gap-2">
      <div class="w-7 h-7 bg-primary rounded-lg flex items-center justify-center text-primary-fg text-sm font-bold">B</div>
      <span class="font-bold text-ink text-base">BIZLQ</span>
      <span class="text-ink-2 text-sm">· Inventory made trustworthy</span>
    </div>
    <div class="flex items-center gap-2 text-sm text-ink-2">
      <a href="#features" class="inline-flex items-center h-11 px-3 hover:text-ink">Features</a>
      <a href="#pricing" class="inline-flex items-center h-11 px-3 hover:text-ink">Pricing</a>
      <a href="<?= BASE_URL ?>/login.php" class="inline-flex items-center h-11 px-3 hover:text-ink">Sign in</a>
      <a href="<?= BASE_URL ?>/register.php" class="inline-flex items-center h-11 px-3 hover:text-ink">Get started</a>
    </div>
  </div>
  <div class="text-center text-sm text-ink-2 pb-8">&copy; <?= date('Y') ?> BIZLQ. All rights reserved.</div>
</footer>

</body>
</html>
