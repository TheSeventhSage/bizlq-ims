<?php
// Standalone sign-in page for platform operators, same card style as the app sign-in.
?>
<!DOCTYPE html>
<html lang="en" class="h-full bg-canvas">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Sign in · BIZLQ super admin</title>
  <link rel="stylesheet" href="<?= e(BASE_URL . '/assets/vendor/app.css?v=' . (int)@filemtime(PUBLIC_PATH . '/assets/vendor/app.css')) ?>">
</head>
<body class="min-h-full bg-canvas font-sans text-ink">
  <main class="min-h-screen flex flex-col items-center justify-center px-4 py-8">
    <div class="w-full max-w-md">
      <div class="flex items-center justify-center gap-3 mb-6">
        <span class="w-10 h-10 bg-primary text-primary-fg rounded-xl flex items-center justify-center shrink-0"><?= ui_icon('box', 'w-6 h-6', 2) ?></span>
        <span class="text-base font-bold text-ink">BIZLQ super admin</span>
      </div>

      <div class="<?= bz_card_class() ?> p-6 sm:p-8">
        <h1 class="text-2xl font-bold text-ink">Sign in</h1>
        <p class="mt-1 text-base text-ink-2">Platform operators only.</p>

        <?php if ($error): ?>
        <div class="mt-4 px-4 py-3 rounded-lg bg-danger-bg text-danger-fg text-sm font-medium" role="alert"><?= e($error) ?></div>
        <?php endif; ?>

        <form method="POST" class="mt-6 space-y-4">
          <?= CSRF::field() ?>
          <?= bz_field('Username', bz_input('username', ['id' => 'username', 'type' => 'text', 'required' => true, 'autocomplete' => 'username', 'value' => $_POST['username'] ?? '']), ['for' => 'username']) ?>
          <?= bz_field('Password', bz_input('password', ['id' => 'password', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password']), ['for' => 'password']) ?>
          <?= bz_button('Sign in', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
        </form>
      </div>
    </div>
  </main>
</body>
</html>
