<?php
// The requested page name, the same for old and routed pages.
if (!function_exists('bz_self')) { function bz_self(): string { return basename((string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH)); } }
// ── Site-wide notifications ──────────────────────────────────────────────────
// Shown behind the header bell; data comes from buildNotifications().
$notifications = (class_exists('Auth') && Auth::check() && function_exists('buildNotifications'))
    ? buildNotifications() : [];
$notifCount = count($notifications);

// Business-day state drives the persistent header day button. Hidden in continuous mode
// (Enterprise) which those tenants trade without an open/close day (FR-RECON-10).
if (class_exists('Auth') && Auth::check() && !empty($_SESSION['tenant_id'])) \Ims\Modules\Day\Day::rollover(Tenant::id(), date('Y-m-d'));
$continuousMode = class_exists('ReconPolicy') && class_exists('Auth') && Auth::check() && !ReconPolicy::isManual();
$dayRec   = (!$continuousMode && class_exists('Auth') && Auth::check()) ? BusinessDayModel::today() : null;
$dayState = $dayRec === null ? 'none' : $dayRec['status'];

// Shared icon paths (Heroicons outline) and tone tokens for notices.
$notifIcons = [
  'calendar' => 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5',
  'warning'  => 'M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126zM12 15.75h.007v.008H12v-.008z',
  'check'    => 'M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z',
  'lock'     => 'M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z',
  'box'      => 'M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5m16.5 0a48.667 48.667 0 00-16.5 0m16.5 0c.13.02.259.04.388.062M3.75 7.5c-.13.02-.259.04-.388.062m0 0A2.25 2.25 0 002.25 9.75v.516m18.9-2.454A2.25 2.25 0 0121.75 9.75v.516M10 11.25h4',
  'bell'     => 'M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0',
  'sunrise'  => 'M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z',
  'building' => 'M3.75 21h16.5M4.5 3h15M5.25 3v18m13.5-18v18M9 6.75h1.5m-1.5 3h1.5m-1.5 3h1.5m3-6H15m-1.5 3H15m-1.5 3H15M9 21v-3.375c0-.621.504-1.125 1.125-1.125h3.75c.621 0 1.125.504 1.125 1.125V21',
];
// Notice tone -> left accent bar + icon chip. All semantic tokens (global palette).
$notifTones = [
  'red'    => ['accent'=>'border-l-danger',    'chip'=>'bg-danger-bg text-danger-fg'],
  'amber'  => ['accent'=>'border-l-warning',   'chip'=>'bg-warning-bg text-warning-fg'],
  'green'  => ['accent'=>'border-l-success',   'chip'=>'bg-success-bg text-success-fg'],
  'slate'  => ['accent'=>'border-l-line-2',    'chip'=>'bg-surface-2 text-ink-2'],
  'indigo' => ['accent'=>'border-l-secondary', 'chip'=>'bg-secondary-soft text-secondary-strong'],
];
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-canvas">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle ?? 'Inventory') ?> · BIZLQ Inventory</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/vendor/app.css') ?>">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/core/bizlq-ui.css?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/core/bizlq-ui.css') ?>">
  <script src="<?= BASE_URL ?>/assets/core/bizz.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/core/bizz.js') ?>" defer></script>
  <script src="<?= BASE_URL ?>/assets/core/busy.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/core/busy.js') ?>" defer></script>
  <script src="<?= BASE_URL ?>/assets/core/sheet.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/core/sheet.js') ?>" defer></script>
  <script src="<?= BASE_URL ?>/assets/core/rows.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/core/rows.js') ?>" defer></script>
  <script src="<?= BASE_URL ?>/assets/vendor/chart.umd.min.js"></script>
</head>
<body class="h-full flex font-sans text-ink" x-data="{ sidebarOpen: false, notifOpen: false }">

<!-- ── SIDEBAR (product shell: green) ───────────────────────────────────────── -->
<aside id="sidebar"
  class="fixed inset-y-0 left-0 z-50 w-64 bg-shell text-shell-fg flex flex-col transform transition-transform duration-200
         -translate-x-full lg:translate-x-0 lg:static lg:inset-auto border-r border-shell-line"
  :class="{ 'translate-x-0': sidebarOpen, '-translate-x-full': !sidebarOpen }">

  <!-- Product lockup: BIZLQ house mark + product name -->
  <div class="flex items-center gap-3 px-5 py-5 border-b border-shell-line">
    <div class="w-9 h-9 bg-primary rounded-xl flex items-center justify-center shrink-0 shadow-sm">
      <svg class="w-5 h-5 text-primary-fg" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
          d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10"/>
      </svg>
    </div>
    <div class="leading-tight min-w-0">
      <span class="block text-white font-extrabold text-lg tracking-tight">Inventory</span>
      <span class="block text-[11px] font-semibold text-shell-muted tracking-wide">BIZLQ ecosystem</span>
    </div>
  </div>

  <!-- Nav -->
  <nav class="flex-1 px-3 py-4 space-y-1 overflow-y-auto">
    <?php
    $tierOn = class_exists('Tier') && Auth::check();
    $feat   = fn(string $f) => $tierOn && Tier::feature($f);
    $can    = fn(string $p) => Auth::check() && Permission::can($p);

    // Online orders link carries a count of waiting orders.
    $ordersLink = null;
    if (class_exists('OrderModel') && Auth::check() && !empty($_SESSION['tenant_id']) && $can('sales.record')) {
        $ordOn = (int)Database::fetchValue('SELECT orders_enabled FROM tenants WHERE id = ?', [(int)$_SESSION['tenant_id']]) === 1;
        if ($ordOn || $can('settings.manage')) {
            $ordNew = $ordOn ? OrderModel::countNew((int)$_SESSION['tenant_id']) : 0;
            $ordersLink = ['href'=>'orders.php', 'icon'=>'receipt', 'label'=>'Online orders' . ($ordNew > 0 ? ' (' . $ordNew . ')' : '')];
        }
    }
    $returnsLink = null;
    if ($feat('returns')) {
        if ($can('returns.create')) $returnsLink = ['href'=>'returns.php', 'icon'=>'refresh', 'label'=>'Returns'];
    } elseif ($tierOn) {
        $returnsLink = ['href'=>'returns.php', 'icon'=>'refresh', 'label'=>'Refunds'];
    }

    $navSections = [
      ['label' => null, 'items' => [
        ['href'=>'index.php',     'icon'=>'home',     'label'=>'Home'],
        ['href'=>'sales.php',     'icon'=>'shopping', 'label'=>'Sales'],
        $ordersLink,
        $returnsLink,
        ['href'=>'expenses.php',  'icon'=>'receipt',  'label'=>'Expenses'],
        $continuousMode ? null : ['href'=>'opening_stock.php', 'icon'=>'sunrise', 'label'=>'Day openings'],
        ['href'=>'closing_stock.php', 'icon'=>'sunset', 'label'=>$continuousMode ? 'Day history' : 'Day closings'],
      ]],
      ['label' => 'Products and Stock', 'items' => [
        ['href'=>'inventory.php',    'icon'=>'layers',  'label'=>'Stock'],
        ['href'=>'stock_intake.php', 'icon'=>'scan',    'label'=>'Add new stock'],
        ['href'=>'products',         'icon'=>'package', 'label'=>'Products'],
        ['href'=>'categories',       'icon'=>'tag',     'label'=>'Categories'],
      ]],
      ['label' => 'Money', 'items' => [
        ['href'=>'financial.php', 'icon'=>'trending', 'label'=>'Profit & loss'],
        ['href'=>'reports.php',   'icon'=>'chart',    'label'=>'Reports'],
        ['href'=>'holding_cost.php', 'icon'=>'trending', 'label'=>'Holding cost'],
        ($feat('tax') && $can('financials.view')) ? ['href'=>'vat_report.php', 'icon'=>'receipt', 'label'=>'VAT report'] : null,
        Plan::isPro() ? ['href'=>'analytics.php',         'icon'=>'chart',    'label'=>'Analytics',      'pro'=>true] : null,
        Plan::isPro() ? ['href'=>'product_lifecycle.php', 'icon'=>'trending', 'label'=>'Product trends', 'pro'=>true] : null,
      ]],
    ];
    if ($feat('purchasing') && $can('purchasing.manage')) {
        $navSections[] = ['label' => 'Buying', 'items' => [
            ['href'=>'suppliers.php',       'icon'=>'truck',    'label'=>'Suppliers'],
            ['href'=>'purchase_orders.php', 'icon'=>'receipt',  'label'=>'Supplier orders'],
            ['href'=>'reorder.php',         'icon'=>'trending', 'label'=>'What to restock'],
        ]];
    }
    $custItems = [];
    if ($feat('customers') && $can('customers.manage')) {
        $custItems[] = ['href'=>'customers.php', 'icon'=>'users',   'label'=>'Customers'];
        $custItems[] = ['href'=>'invoices.php',  'icon'=>'receipt', 'label'=>'Invoices'];
    }
    if (class_exists('Crm') && Auth::check() && !empty($_SESSION['tenant_id']) && Crm::tenantEnabled() && $can('crm.manage')) {
        $custItems[] = ['href'=>'customer_sync.php', 'icon'=>'refresh', 'label'=>'Customer sync'];
    }
    if ($custItems) $navSections[] = ['label' => 'Customers', 'items' => $custItems];

    // Rarely used pages share the single "More" dropdown.
    $more = [
        ['href'=>'movements.php',   'icon'=>'history', 'label'=>'Stock history'],
        ['href'=>'cycle_count.php', 'icon'=>'refresh', 'label'=>'Count stock'],
        ($feat('cash_up') && $can('financials.view')) ? ['href'=>'cash_up.php', 'icon'=>'trending', 'label'=>'Count the till'] : null,
    ];
    if ($feat('locations') && $can('locations.manage')) {
        $more[] = ['href'=>'locations',     'icon'=>'layers',  'label'=>'Branches'];
        $more[] = ['href'=>'transfers.php', 'icon'=>'refresh', 'label'=>'Move stock'];
    }
    if (($feat('uom') || $feat('batches') || $feat('barcodes')) && $can('products.manage')) {
        $more[] = ['href'=>'product_units.php', 'icon'=>'tag', 'label'=>'Units & barcodes'];
        if ($feat('batches')) $more[] = ['href'=>'batches.php', 'icon'=>'package', 'label'=>'Batches'];
    }
    if ($feat('tax') && $can('tax.manage')) $more[] = ['href'=>'tax-classes', 'icon'=>'percent', 'label'=>'Tax rates'];
    if ($feat('rbac') && $can('users.manage')) {
        $more[] = ['href'=>'users.php', 'icon'=>'users',  'label'=>'Staff'];
        $more[] = ['href'=>'roles.php', 'icon'=>'shield', 'label'=>'Staff roles'];
    }
    if ($tierOn && Tier::isEnterprise()) {
        if ($feat('audit') && $can('audit.view')) $more[] = ['href'=>'audit_log.php',     'icon'=>'history', 'label'=>'Activity log'];
        if ($can('financials.view'))              $more[] = ['href'=>'export.php',        'icon'=>'chart',   'label'=>'Download data'];
        if ($can('settings.manage'))              $more[] = ['href'=>'notifications.php', 'icon'=>'refresh', 'label'=>'Alerts'];
        if ($feat('api') && $can('api.manage'))   $more[] = ['href'=>'api_tokens.php',    'icon'=>'shield',  'label'=>'API keys'];
    }
    $navSections[] = ['label' => 'More', 'collapse' => true, 'items' => $more];
    $navSections[] = ['label' => null, 'items' => [['href'=>'settings', 'icon'=>'shield', 'label'=>'Settings']]];
    foreach ($navSections as $si => $sec) {
        $navSections[$si]['items'] = array_values(array_filter($sec['items']));
        if (!$navSections[$si]['items']) unset($navSections[$si]);
    }

    // Links the user cannot open are hidden; sections left empty go too.
    if (class_exists('PageGuard') && Auth::check()) {
        foreach ($navSections as $si => $sec) {
            $navSections[$si]['items'] = array_values(array_filter($sec['items'], fn($it) => PageGuard::canOpen(strtok($it['href'], '?'))));
            if (!$navSections[$si]['items']) unset($navSections[$si]);
        }
        $navSections = array_values($navSections);
    }
    $currentFile = $activeNav ?? bz_self();   // routed pages pass their menu entry; old pages use filename
    $icons = [
      'home'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6"/>',
      'package'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10"/>',
      'tag'      => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 7h.01M7 3h5c.512 0 1.024.195 1.414.586l7 7a2 2 0 010 2.828l-5 5a2 2 0 01-2.828 0l-7-7A1.994 1.994 0 013 10V5a2 2 0 012-2z"/>',
      'layers'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"/>',
      'history'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/>',
      'refresh'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>',
      'sunrise'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 12H3m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"/>',
      'sunset'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"/>',
      'shopping' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/>',
      'receipt'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/>',
      'trending' => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/>',
      'chart'    => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>',
      'users'    => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a4 4 0 00-3-3.87M9 20H4v-2a4 4 0 013-3.87m6-1.13a4 4 0 10-4-4 4 4 0 004 4zm6 0a3 3 0 10-2.5-4.5"/>',
      'shield'   => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>',
      'truck'    => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17a2 2 0 11-4 0 2 2 0 014 0zM19 17a2 2 0 11-4 0 2 2 0 014 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16V6a1 1 0 00-1-1H4a1 1 0 00-1 1v10a1 1 0 001 1h1m8-1a1 1 0 01-1 1H9m4-1V8a1 1 0 011-1h2.586a1 1 0 01.707.293l3.414 3.414a1 1 0 01.293.707V16a1 1 0 01-1 1h-1m-6-1a1 1 0 001 1h1M5 17a2 2 0 104 0m-4 0a2 2 0 114 0m6 0a2 2 0 104 0m-4 0a2 2 0 114 0"/>',
      'percent'  => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 12a7 7 0 11-14 0 7 7 0 0114 0z"/>',
      'scan'     => '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V5a1 1 0 011-1h3M4 16v3a1 1 0 001 1h3m9-16h3a1 1 0 011 1v3m-4 12h3a1 1 0 001-1v-3M5 12h14"/>',
    ];
    $linkBase = 'flex items-center gap-3 px-4 min-h-[44px] rounded-lg transition-all text-sm font-medium';

    $renderLink = function (array $item) use ($currentFile, $icons, $linkBase) {
        $isActive  = $currentFile === $item['href'];
        $linkClass = $linkBase . ($isActive
            ? ' bg-primary text-primary-fg shadow-sm'
            : ' text-shell-muted hover:bg-shell-2 hover:text-white');
        ?>
        <a href="<?= BASE_URL ?>/<?= $item['href'] ?>" class="<?= $linkClass ?>">
          <svg class="w-5 h-5 flex-shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <?= $icons[$item['icon']] ?>
          </svg>
          <span class="flex-1 min-w-0 truncate"><?= e($item['label']) ?></span>
          <?php if (!empty($item['pro'])): ?><span class="text-xs font-semibold text-warning">Pro</span><?php endif; ?>
        </a>
        <?php
    };

    foreach ($navSections as $section):
      if ($section['label'] === null):
        echo '<div class="pt-2 space-y-1">';
        foreach ($section['items'] as $item) { $renderLink($item); }
        echo '</div>';
        continue;
      endif;
      if (empty($section['collapse'])):
    ?>
    <div class="pt-3">
      <p class="px-4 pb-1 text-xs font-semibold text-shell-muted"><?= e($section['label']) ?></p>
      <div class="space-y-1"><?php foreach ($section['items'] as $item) { $renderLink($item); } ?></div>
    </div>
    <?php
        continue;
      endif;
      $containsActive = false;
      foreach ($section['items'] as $it) { if ($it['href'] === $currentFile) { $containsActive = true; } }
    ?>
    <div x-data="{ open: <?= $containsActive ? 'true' : 'false' ?> }" class="pt-3">
      <button type="button" @click="open = !open" :aria-expanded="open.toString()"
              class="w-full flex items-center justify-between px-4 min-h-[44px] rounded-lg text-xs font-semibold text-shell-muted hover:text-white hover:bg-shell-2/60">
        <span><?= e($section['label']) ?></span>
        <svg class="w-4 h-4 transition-transform duration-200" :class="{ 'rotate-180': open }"
             fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
        </svg>
      </button>
      <div x-show="open" x-cloak class="mt-1 space-y-1">
        <?php foreach ($section['items'] as $item) { $renderLink($item); } ?>
      </div>
    </div>
    <?php endforeach; ?>
  </nav>

  <?php if (Auth::check() && !Plan::isEnterprisePlan()): $goEnt = Plan::isPro(); ?>
  <div class="px-4 pt-4">
    <a href="<?= BASE_URL ?>/upgrade.php" class="flex items-center justify-center h-11 rounded-lg bg-primary text-primary-fg text-sm font-semibold hover:bg-primary-strong">
      <?= $goEnt ? 'Upgrade to Enterprise' : 'Upgrade to Pro' ?>
    </a>
  </div>
  <?php endif; ?>
  <!-- User info -->
  <div class="px-4 py-4 border-t border-shell-line">
    <div class="flex items-center gap-3">
      <div class="w-8 h-8 bg-primary rounded-full flex items-center justify-center text-primary-fg text-sm font-bold">
        <?= strtoupper(substr(Auth::user()['username'] ?? 'U', 0, 1)) ?>
      </div>
      <div class="flex-1 min-w-0">
        <p class="text-sm font-medium text-white truncate"><?= e(Auth::user()['username'] ?? '') ?></p>
        <p class="text-xs text-shell-muted"><a href="<?= BASE_URL ?>/security.php" class="hover:text-white">Security</a></p>
      </div>
      <form method="POST" action="<?= BASE_URL ?>/logout.php" class="contents">
      <?= CSRF::field() ?>
      <button type="submit" title="Sign out" aria-label="Sign out"
         class="inline-flex items-center justify-center w-11 h-11 -mr-2 rounded-lg text-shell-muted hover:text-danger transition-colors">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
            d="M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1"/>
        </svg>
      </button>
      </form>
    </div>
  </div>
</aside>

<!-- Overlay for mobile -->
<div class="fixed inset-0 bg-black/50 z-40 lg:hidden"
     x-show="sidebarOpen" @click="sidebarOpen=false"
     x-cloak></div>

<!-- ── MAIN CONTENT ──────────────────────────────────────────────────────────── -->
<div class="flex-1 flex flex-col min-w-0 overflow-hidden">

  <!-- Top bar -->
  <header class="bg-surface border-b border-line px-4 sm:px-6 h-14 lg:h-[72px] flex items-center gap-3 sm:gap-4 flex-shrink-0">
    <button class="lg:hidden inline-flex items-center justify-center w-11 h-11 -ml-2 rounded-lg hover:bg-surface-2 text-ink-2" @click="sidebarOpen=true" aria-label="Open menu">
      <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
      </svg>
    </button>
    <div class="flex-1 min-w-0">
      <h1 class="text-base lg:text-2xl font-bold tracking-tight text-ink truncate lg:leading-tight"><?= e($GLOBALS['bz_title'] ?? ($pageTitle ?? 'Dashboard')) ?></h1>
      <?php if (!empty($GLOBALS['bz_subtitle'])): ?><p class="text-sm text-ink-3 truncate"><?= bz_text($GLOBALS['bz_subtitle']) ?></p><?php endif; ?>
    </div>
    <?php if (Plan::inTrial()): $tdl = Plan::trialDaysLeft(); ?>
    <span class="px-3 py-1.5 bg-warning-bg text-warning-fg rounded-lg text-xs font-semibold whitespace-nowrap">
      Trial: <?= (int)$tdl ?> day<?= $tdl == 1 ? '' : 's' ?> left
    </span>
    <?php endif; ?>

    <?php if (class_exists('Auth') && Auth::check()): ?>
    <?php if (!$continuousMode): /* daily-mode day button; continuous tenants have no open/close day (FR-RECON-10) */ ?>
    <?php if ($dayState === 'open'): ?>
    <a href="<?= BASE_URL ?>/closing_stock.php?gate=1&amp;date=<?= e((string)($dayRec['date'] ?? date('Y-m-d'))) ?>"
       aria-label="Close day" class="inline-flex items-center justify-center gap-2 h-11 min-w-[2.75rem] px-3 sm:px-4 bg-ink hover:opacity-90 text-white rounded-lg text-sm font-semibold whitespace-nowrap">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons['lock'] ?>"/></svg>
      <span class="hidden sm:inline">Close day</span>
    </a>
    <?php elseif ($dayState === 'none'): ?>
    <a href="<?= BASE_URL ?>/opening_stock.php?gate=1"
       aria-label="Open day" class="inline-flex items-center justify-center gap-2 h-11 min-w-[2.75rem] px-3 sm:px-4 bg-warning hover:brightness-95 text-white rounded-lg text-sm font-semibold whitespace-nowrap">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons['sunrise'] ?>"/></svg>
      <span class="hidden sm:inline">Open day</span>
    </a>
    <?php else: /* closed */ ?>
    <span class="hidden sm:inline-flex items-center gap-2 h-11 px-4 bg-surface-2 text-ink-3 rounded-lg text-sm font-medium whitespace-nowrap">
      <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons['lock'] ?>"/></svg>
      Day closed
    </span>
    <?php endif; ?>
    <?php endif; /* !$continuousMode */ ?>

    <!-- Notification bell -> opens the drawer -->
    <button type="button" @click="notifOpen = true" aria-label="Notifications"
            class="relative inline-flex items-center justify-center w-11 h-11 rounded-lg text-ink-2 hover:text-ink hover:bg-surface-2 transition-colors">
      <svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.7"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons['bell'] ?>"/></svg>
      <?php if ($notifCount > 0): ?>
      <span class="absolute -top-0.5 -right-0.5 min-w-[1.15rem] h-[1.15rem] px-1 bg-danger text-white text-[0.65rem] font-bold rounded-full flex items-center justify-center ring-2 ring-surface">
        <?= $notifCount > 9 ? '9+' : $notifCount ?>
      </span>
      <?php endif; ?>
    </button>
    <?php endif; ?>

    <?php if (class_exists('Tier') && Auth::check() && Tier::isEnterprise()): ?>
    <span class="hidden sm:inline-flex items-center gap-1.5 px-2.5 py-1 bg-secondary-soft text-secondary-strong rounded-lg text-xs font-semibold whitespace-nowrap">
      <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.9"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons['building'] ?>"/></svg>
      Enterprise
    </span>
    <?php endif; ?>

    <span class="hidden md:inline text-sm text-ink-3 whitespace-nowrap"><?= date('D, d M Y') ?></span>
  </header>

  <?= ui_bizz(Flash::get()) ?>

  <!-- Page content -->
  <main class="flex-1 overflow-y-auto p-4 sm:p-6">
    <?php if (class_exists('CurrentContext') && CurrentContext::get() && CurrentContext::get()->access === 'expired'): ?>
    <div class="mb-4 rounded-xl border border-warning/30 bg-warning-bg px-4 py-3 text-sm text-warning-fg" role="status">Your plan has ended, so this business is read-only. You can still view and export your records. <?= Permission::can('billing.manage') ? '<a class="font-semibold underline" href="' . BASE_URL . '/upgrade.php">Renew</a>' : 'Ask the owner to renew.' ?></div>
    <?php endif; ?>
    <?= $content ?? '' ?>
  </main>
<?php
  $onSale  = bz_self() === 'sales.php' && ($_GET['action'] ?? '') === 'new';
  $bzTabs  = [];
  if (class_exists('Auth') && Auth::check() && !$onSale) {
      $self = bz_self();
      foreach ([['index.php', 'Home', 'M3 11l9-8 9 8v9a1 1 0 01-1 1h-5v-6H9v6H4a1 1 0 01-1-1v-9z'],
                ['inventory.php', 'Stock', 'M5 4v16M12 4v16M19 4v16M3 9h4M10 15h4M17 8h4'],
                ['sales.php?action=new', 'Sell', 'M12 5v14M5 12h14'],
                ['products.php', 'Products', 'M21 8l-9-5-9 5v8l9 5 9-5V8zM3 8l9 5 9-5M12 13v8']] as $bt) {
          if (PageGuard::canOpen(strtok($bt[0], '?'))) $bzTabs[] = $bt + [3 => $bt[1] !== 'Sell' && ($self === strtok($bt[0], '?') || (isset($activeNav) && $activeNav . '.php' === strtok($bt[0], '?')))];
      }
  }
?>
<?php if ($bzTabs): ?>
  <nav class="lg:hidden flex-shrink-0 flex items-stretch h-16 bg-surface border-t border-line" aria-label="Main">
    <?php foreach ($bzTabs as $bt): ?>
    <?php if ($bt[1] === 'Sell'): ?>
    <a href="<?= BASE_URL ?>/<?= e($bt[0]) ?>" class="flex-1 flex items-center justify-center" aria-label="New sale">
      <span class="w-12 h-12 rounded-xl bg-primary text-primary-fg flex items-center justify-center"><svg class="w-6 h-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $bt[2] ?>"/></svg></span>
    </a>
    <?php else: ?>
    <a href="<?= BASE_URL ?>/<?= e($bt[0]) ?>" <?= $bt[3] ? 'aria-current="page" ' : '' ?>class="flex-1 flex flex-col items-center justify-center gap-0.5 text-xs <?= $bt[3] ? 'text-primary-strong font-semibold' : 'text-ink-3 font-medium' ?>">
      <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="<?= $bt[2] ?>"/></svg><?= e($bt[1]) ?>
    </a>
    <?php endif; ?>
    <?php endforeach; ?>
    <button type="button" @click="sidebarOpen=true" class="flex-1 flex flex-col items-center justify-center gap-0.5 text-xs font-medium text-ink-3">
      <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M5 12h.01M12 12h.01M19 12h.01"/></svg>More
    </button>
  </nav>
<?php endif; ?>
</div>

<?php if (class_exists('Auth') && Auth::check()): ?>
<!-- ── NOTIFICATION DRAWER ────────────────────────────────────────────────────
     Slides in from the right; lists every active notification. -->
<div x-show="notifOpen" x-cloak class="fixed inset-0 z-[60]">
  <div class="absolute inset-0 bg-black/40 backdrop-blur-[1px]" @click="notifOpen=false"
       x-show="notifOpen"
       x-transition:enter="ease-out duration-200" x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
       x-transition:leave="ease-in duration-150"  x-transition:leave-start="opacity-100" x-transition:leave-end="opacity-0"></div>

  <div class="absolute inset-y-0 right-0 w-full max-w-sm bg-canvas shadow-2xl flex flex-col"
       @keydown.escape.window="notifOpen=false"
       x-show="notifOpen"
       x-transition:enter="transform ease-out duration-300" x-transition:enter-start="translate-x-full" x-transition:enter-end="translate-x-0"
       x-transition:leave="transform ease-in duration-200"  x-transition:leave-start="translate-x-0"   x-transition:leave-end="translate-x-full">

    <!-- Drawer header -->
    <div class="flex items-center justify-between px-5 py-4 border-b border-line bg-surface flex-shrink-0">
      <div class="flex items-center gap-2">
        <h2 class="text-base font-semibold text-ink">Notifications</h2>
        <?php if ($notifCount > 0): ?>
        <span class="px-2 py-0.5 bg-surface-2 text-ink-2 text-xs font-semibold rounded-full"><?= $notifCount ?></span>
        <?php endif; ?>
      </div>
      <button @click="notifOpen=false" class="p-1.5 rounded-lg text-ink-3 hover:text-ink hover:bg-surface-2 transition-colors" aria-label="Close">
        <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
      </button>
    </div>

    <!-- Drawer body -->
    <div class="flex-1 overflow-y-auto p-4 space-y-3">
      <?php if ($notifCount === 0): ?>
      <div class="text-center py-20">
        <div class="w-14 h-14 mx-auto rounded-full bg-success-bg text-success-fg flex items-center justify-center mb-4">
          <svg class="w-7 h-7" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons['check'] ?>"/></svg>
        </div>
        <p class="text-sm font-medium text-ink-2">You're all caught up</p>
        <p class="text-xs text-ink-3 mt-1">No notifications right now.</p>
      </div>
      <?php else: foreach ($notifications as $n): $t = $notifTones[$n['tone']]; ?>
      <div class="flex items-start gap-3 rounded-xl border border-line border-l-4 <?= $t['accent'] ?> bg-surface p-3.5 shadow-sm">
        <div class="flex-shrink-0 w-9 h-9 rounded-lg <?= $t['chip'] ?> flex items-center justify-center">
          <svg class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8"><path stroke-linecap="round" stroke-linejoin="round" d="<?= $notifIcons[$n['icon']] ?>"/></svg>
        </div>
        <div class="flex-1 min-w-0">
          <p class="text-sm font-semibold text-ink leading-snug"><?= $n['title'] ?></p>
          <?php if (!empty($n['body'])): ?>
          <p class="text-xs text-ink-2 mt-0.5 leading-snug"><?= $n['body'] ?></p>
          <?php endif; ?>
          <?php if (!empty($n['action'])): ?>
          <a href="<?= $n['action']['href'] ?>" class="mt-2 inline-flex items-center gap-1 text-xs font-semibold text-primary-strong hover:text-primary transition-colors">
            <?= $n['action']['label'] ?>
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 5l7 7-7 7"/></svg>
          </a>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; endif; ?>
    </div>
  </div>
</div>

<?php endif; ?>

<!-- Alpine.js for sidebar toggle -->
<script src="<?= BASE_URL ?>/assets/js/ui.js" defer></script>
<script src="<?= BASE_URL ?>/assets/js/components.js" defer></script>
<script src="<?= BASE_URL ?>/assets/vendor/alpine.csp.min.js" defer></script>
</body>
</html>
