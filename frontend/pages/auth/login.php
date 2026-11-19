<?php
$authHeading = 'Sign in';
$authLead    = 'Welcome back.';
$authErrors  = [$error];
$authFooter  = '<p>Don\'t have an account? <a href="' . e(BASE_URL . '/register.php') . '" class="inline-flex items-center min-h-[44px] font-semibold text-primary-strong hover:underline">Create account</a></p>'
             . '<p><a href="' . e(BASE_URL . '/landing.php') . '" class="inline-flex items-center min-h-[44px] text-sm text-ink-3 hover:text-ink">Back to home</a></p>';
?>
<form method="POST" class="space-y-4">
  <?= CSRF::field() ?>
  <?= bz_field('Username or email', bz_input('username', ['id' => 'username', 'type' => 'text', 'required' => true, 'autocomplete' => 'username', 'value' => $_POST['username'] ?? '']), ['for' => 'username']) ?>
  <?= bz_field('Password', bz_input('password', ['id' => 'password', 'type' => 'password', 'required' => true, 'autocomplete' => 'current-password']), ['for' => 'password']) ?>
  <div class="flex justify-end">
    <a href="<?= e(BASE_URL . '/forgot_password.php') ?>" class="inline-flex items-center min-h-[44px] text-sm font-semibold text-primary-strong hover:underline">Forgot your password?</a>
  </div>
  <?= bz_button('Sign in', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
</form>
