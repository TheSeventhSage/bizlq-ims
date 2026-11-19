<?php
$authHeading = 'Reset your password';
$authLead    = $done ? '' : 'We\'ll email you a secure link.';
$authErrors  = [$error];
$backLink    = bz_button('Back to sign in', ['href' => BASE_URL . '/login.php', 'variant' => 'secondary', 'size' => 'lg', 'class' => 'w-full']);
?>
<?php if ($done): ?>
<div class="flex items-start gap-3 text-success-fg">
  <span class="mt-0.5 shrink-0"><?= ui_icon('check-circle', 'w-6 h-6', 2) ?></span>
  <p class="text-base text-ink">If an account exists for that email, a reset link is on its way. It expires in 1 hour.</p>
</div>
<div class="mt-6"><?= $backLink ?></div>
<?php else: ?>
<form method="POST" class="space-y-4">
  <?= CSRF::field() ?>
  <?= bz_field('Email address', bz_input('email', ['id' => 'email', 'type' => 'email', 'required' => true, 'autocomplete' => 'email', 'value' => $_POST['email'] ?? '', 'placeholder' => 'you@business.com']), ['for' => 'email']) ?>
  <?= bz_button('Send reset link', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
  <div class="text-center"><a href="<?= e(BASE_URL . '/login.php') ?>" class="inline-flex items-center min-h-[44px] text-sm font-semibold text-primary-strong hover:underline">Back to sign in</a></div>
</form>
<?php endif; ?>
