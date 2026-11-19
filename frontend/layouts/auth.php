<?php
// Page files set: $authHeading, $authLead, $authErrors, $authFooter; entry sets $authTitle.
$authHeading = (string)($authHeading ?? '');
$authLead    = (string)($authLead ?? '');
$authErrors  = array_values(array_filter((array)($authErrors ?? []), 'strlen'));
$authFooter  = (string)($authFooter ?? '');
$authFlash   = Flash::get();
$flashTone   = ['success' => 'bg-success-bg text-success-fg', 'warning' => 'bg-warning-bg text-warning-fg', 'info' => 'bg-info-bg text-info-fg'];
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-canvas">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($authTitle ?? 'Sign in') ?> · BIZLQ Inventory</title>
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/vendor/app.css?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/vendor/app.css') ?>">
</head>
<body class="min-h-full bg-canvas font-sans text-ink">
  <main class="min-h-screen flex flex-col items-center justify-center px-4 py-8">
    <div class="w-full max-w-md">
      <div class="flex items-center justify-center gap-3 mb-6">
        <span class="w-10 h-10 bg-primary text-primary-fg rounded-xl flex items-center justify-center shrink-0"><?= ui_icon('box', 'w-6 h-6', 2) ?></span>
        <span class="text-base font-bold text-ink">BIZLQ Inventory</span>
      </div>

      <div class="<?= bz_card_class() ?> p-6 sm:p-8">
        <h1 class="text-2xl font-bold text-ink"><?= e($authHeading) ?></h1>
        <?php if ($authLead !== ''): ?><p class="mt-1 text-base text-ink-2"><?= e($authLead) ?></p><?php endif; ?>

        <?php if ($authFlash && ($authFlash['msg'] ?? '') !== ''): ?>
        <div class="mt-4 px-4 py-3 rounded-lg text-sm font-medium <?= $flashTone[$authFlash['type'] ?? ''] ?? 'bg-danger-bg text-danger-fg' ?>" role="status"><?= e((string)$authFlash['msg']) ?></div>
        <?php endif; ?>
        <?php if ($authErrors): ?>
        <div class="mt-4 px-4 py-3 rounded-lg bg-danger-bg text-danger-fg text-sm font-medium space-y-1" role="alert">
          <?php foreach ($authErrors as $err): ?><p><?= e((string)$err) ?></p><?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="mt-6"><?= $content ?? '' ?></div>
      </div>

      <?php if ($authFooter !== ''): ?>
      <div class="mt-6 text-center text-base text-ink-2 space-y-1"><?= $authFooter ?></div>
      <?php endif; ?>
    </div>
  </main>
</body>
</html>
