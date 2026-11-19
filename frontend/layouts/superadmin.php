<?php
$saTitle = (string)($GLOBALS['bz_title'] ?? ($pageTitle ?? 'Tenants'));
$saSub   = (string)($GLOBALS['bz_subtitle'] ?? '');
$saUser  = (string)(SuperAdminAuth::username() ?? 'admin');
$asset   = fn(string $p): string => BASE_URL . $p . '?v=' . (int)@filemtime(PUBLIC_PATH . $p);
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-canvas">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($pageTitle ?? $saTitle) ?> · BIZLQ super admin</title>
  <link rel="stylesheet" href="<?= e($asset('/assets/vendor/app.css')) ?>">
  <link rel="stylesheet" href="<?= e($asset('/assets/core/bizlq-ui.css')) ?>">
  <script src="<?= e($asset('/assets/js/ui.js')) ?>" defer></script>
  <script src="<?= e($asset('/assets/core/bizz.js')) ?>" defer></script>
  <script src="<?= e($asset('/assets/core/busy.js')) ?>" defer></script>
  <script src="<?= e($asset('/assets/core/sheet.js')) ?>" defer></script>
  <script src="<?= e($asset('/assets/core/rows.js')) ?>" defer></script>
</head>
<body class="h-full flex flex-col font-sans text-ink">

<header class="bg-shell text-shell-fg border-b border-shell-line px-4 sm:px-6 h-14 lg:h-[72px] flex items-center gap-3 sm:gap-4 shrink-0">
  <a href="<?= e(BASE_URL . '/superadmin/index.php') ?>" class="flex items-center gap-3 shrink-0" aria-label="Tenants">
    <span class="w-9 h-9 bg-primary text-primary-fg rounded-xl flex items-center justify-center"><?= ui_icon('box', 'w-5 h-5', 2) ?></span>
    <span class="hidden sm:block text-base font-bold text-white">BIZLQ super admin</span>
  </a>
  <div class="flex-1 min-w-0">
    <h1 class="text-base lg:text-2xl font-bold tracking-tight text-white truncate lg:leading-tight"><?= e($saTitle) ?></h1>
    <?php if ($saSub !== ''): ?><p class="hidden lg:block text-sm text-shell-muted truncate"><?= bz_text($saSub) ?></p><?php endif; ?>
  </div>
  <a href="<?= e(BASE_URL . '/superadmin/index.php') ?>" class="hidden sm:inline-flex items-center min-h-[44px] px-2 text-sm font-semibold text-shell-muted hover:text-white">Tenants</a>
  <span class="hidden md:inline text-sm text-shell-muted whitespace-nowrap"><?= e($saUser) ?></span>
  <form method="POST" action="<?= e(BASE_URL . '/superadmin/logout.php') ?>" class="contents">
    <?= CSRF::field() ?>
    <?= bz_button('Log out', ['type' => 'submit', 'variant' => 'secondary']) ?>
  </form>
</header>

<?php if (!empty($banner)): ?>
<div class="bg-warning-bg text-warning-fg px-4 sm:px-6 py-3 text-sm font-semibold shrink-0" role="status"><?= e($banner) ?> · Read only</div>
<?php endif; ?>

<?= ui_bizz(Flash::get()) ?>

<main class="flex-1 min-h-0 overflow-y-auto p-4 sm:p-6">
  <?= $content ?? '' ?>
</main>

</body>
</html>
