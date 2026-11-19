<?php
$authHeading = 'Check your authenticator app';
$authLead    = 'Enter the 6-digit code to finish signing in.';
$authErrors  = [$error];
$authFooter  = '<p><a href="' . e(BASE_URL . '/login.php') . '" class="inline-flex items-center min-h-[44px] text-sm font-semibold text-primary-strong hover:underline">Back to sign in</a></p>';
?>
<form method="POST" class="space-y-4">
  <?= CSRF::field() ?>
  <?= bz_field('Code', bz_input('code', ['id' => 'code', 'type' => 'text', 'required' => true, 'autofocus' => true, 'autocomplete' => 'one-time-code', 'inputmode' => 'numeric', 'maxlength' => 20, 'placeholder' => '123456', 'class' => 'text-center tracking-widest']), ['for' => 'code']) ?>
  <?= bz_disclosure('Lost your phone?', '<p class="text-sm text-ink-3">Type one of your recovery codes instead (like k3f9-a2x7). Each works once.</p>') ?>
  <?= bz_button('Verify and sign in', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
</form>
