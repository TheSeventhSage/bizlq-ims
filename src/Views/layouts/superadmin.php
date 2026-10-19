<!DOCTYPE html>
<html lang="en" class="h-full bg-slate-100">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle ?? 'Super Admin') ?> - BIZLQ Super Admin</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css">
  <script src="<?= BASE_URL ?>/assets/js/ui.js" defer></script>
</head>
<body class="h-full flex flex-col">

<!-- Top bar - dark slate with red accent, deliberately distinct from the tenant UI -->
<header class="bg-slate-900 border-b-2 border-red-500 px-6 py-3 flex items-center gap-4 flex-shrink-0">
  <a href="<?= BASE_URL ?>/superadmin/index.php" class="flex items-center gap-2">
    <div class="w-8 h-8 bg-red-500 rounded-lg flex items-center justify-center text-white font-bold text-sm">B</div>
    <span class="text-white font-bold tracking-tight">BIZLQ <span class="text-red-400 font-medium">Super Admin</span></span>
  </a>
  <nav class="flex items-center gap-1 ml-6 text-sm">
    <a href="<?= BASE_URL ?>/superadmin/index.php"
       class="px-3 py-1.5 rounded-lg text-slate-300 hover:bg-slate-800 hover:text-white">Tenants</a>
  </nav>
  <div class="ml-auto flex items-center gap-4 text-sm">
    <span class="text-slate-400"><?= e(SuperAdminAuth::username() ?? 'admin') ?></span>
    <form method="POST" action="<?= BASE_URL ?>/superadmin/logout.php" class="contents">
      <?= CSRF::field() ?>
      <button type="submit" class="px-3 py-1.5 bg-slate-800 hover:bg-red-600 text-slate-200 hover:text-white rounded-lg">Log out</button>
    </form>
  </div>
</header>

<!-- Read-only context banner (set by drill-in views) -->
<?php if (!empty($banner)): ?>
<div class="bg-amber-500 text-white px-6 py-2.5 text-sm font-semibold flex items-center gap-2 flex-shrink-0">
  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
  </svg>
  <?= e($banner) ?> - Read Only
</div>
<?php endif; ?>

<!-- Flash messages -->
<?php $flash = Flash::get(); if ($flash): ?>
<div id="flash-msg" class="mx-6 mt-4 px-4 py-3 rounded-lg text-sm font-medium flex items-center gap-2
  <?= $flash['type'] === 'success' ? 'bg-green-50 text-green-800 border border-green-200' :
      ($flash['type'] === 'error'  ? 'bg-red-50 text-red-800 border border-red-200' :
                                     'bg-amber-50 text-amber-800 border border-amber-200') ?>">
  <?= e($flash['msg']) ?>
  <button class="ml-auto" data-dismiss="flash-msg">×</button>
</div>
<?php endif; ?>

<main class="flex-1 overflow-y-auto p-6">
  <?= $content ?? '' ?>
</main>

</body>
</html>
