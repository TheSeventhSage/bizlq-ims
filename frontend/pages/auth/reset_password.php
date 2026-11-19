<?php
$authHeading = 'Choose a new password';
$authErrors  = [$error];
?>
<?php if (!$reset): ?>
<div class="flex items-start gap-3 text-danger-fg">
  <span class="mt-0.5 shrink-0"><?= ui_icon('alert', 'w-6 h-6', 2) ?></span>
  <p class="text-base text-ink">This reset link is invalid or has expired. Please request a new one.</p>
</div>
<div class="mt-6"><?= bz_button('Request a new link', ['href' => BASE_URL . '/forgot_password.php', 'size' => 'lg', 'class' => 'w-full']) ?></div>
<?php else: ?>
<form method="POST" class="space-y-4">
  <?= CSRF::field() ?>
  <input type="hidden" name="token" value="<?= e($raw) ?>">
  <?= bz_field('New password', bz_input('password', ['id' => 'password', 'type' => 'password', 'required' => true, 'minlength' => 8, 'autocomplete' => 'new-password']), ['for' => 'password', 'hint' => 'At least 8 characters.']) ?>
  <?= bz_field('Confirm password', bz_input('password_confirm', ['id' => 'password_confirm', 'type' => 'password', 'required' => true, 'minlength' => 8, 'autocomplete' => 'new-password']), ['for' => 'password_confirm']) ?>
  <?= bz_button('Set new password', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
</form>
<?php endif; ?>
