<?php
$authHeading = 'Create your account';
$authLead    = (int)TRIAL_DAYS . '-day free trial · no card required';
$authErrors  = $errors;
$signInLink  = '<a href="' . e(BASE_URL . '/login.php') . '" class="inline-flex items-center min-h-[44px] font-semibold text-primary-strong hover:underline">Sign in</a>';
$homeLink    = '<p><a href="' . e(BASE_URL . '/landing.php') . '" class="inline-flex items-center min-h-[44px] text-sm text-ink-3 hover:text-ink">Back to home</a></p>';
if ($pending || $warn) {
    $authHeading = $pending ? 'Check your email' : 'Account created';
    $authLead    = '';
    $authErrors  = [];
}
$authFooter = ($pending || $warn) ? '' : '<p>Already have an account? ' . $signInLink . '</p>' . $homeLink;
?>
<?php if ($pending): ?>
<div class="flex items-start gap-3 text-success-fg">
  <span class="mt-0.5 shrink-0"><?= ui_icon('inbox', 'w-6 h-6', 2) ?></span>
  <p class="text-base text-ink">We've sent a verification link to your inbox. Click it to activate your account and start your free trial.</p>
</div>
<div class="mt-6"><?= bz_button('Back to sign in', ['href' => BASE_URL . '/login.php', 'size' => 'lg', 'class' => 'w-full']) ?></div>
<?php elseif ($warn): ?>
<div class="flex items-start gap-3 text-warning-fg">
  <span class="mt-0.5 shrink-0"><?= ui_icon('alert', 'w-6 h-6', 2) ?></span>
  <p class="text-base text-ink">Your account was created, but the verification email failed to send. Please contact support to verify your account.</p>
</div>
<div class="mt-6"><?= bz_button('Back to sign in', ['href' => BASE_URL . '/login.php', 'size' => 'lg', 'class' => 'w-full']) ?></div>
<?php else: ?>
<form method="POST" class="space-y-6">
  <?= CSRF::field() ?>
  <div class="space-y-4">
    <h2 class="text-base font-semibold text-ink">Your business</h2>
    <?= bz_field('Business name', bz_input('business_name', ['id' => 'business_name', 'type' => 'text', 'required' => true, 'maxlength' => 200, 'value' => $old['business_name']]), ['for' => 'business_name']) ?>
  </div>
  <div class="space-y-4">
    <h2 class="text-base font-semibold text-ink">About you</h2>
    <?= bz_field('Your name', bz_input('username', ['id' => 'username', 'type' => 'text', 'required' => true, 'maxlength' => 100, 'value' => $old['username']]), ['for' => 'username']) ?>
    <?= bz_field('Email address', bz_input('email', ['id' => 'email', 'type' => 'email', 'required' => true, 'maxlength' => 200, 'value' => $old['email']]), ['for' => 'email']) ?>
  </div>
  <div class="space-y-4">
    <h2 class="text-base font-semibold text-ink">Password</h2>
    <?= bz_field('Password', bz_input('password', ['id' => 'password', 'type' => 'password', 'required' => true, 'minlength' => 8, 'autocomplete' => 'new-password']), ['for' => 'password', 'hint' => 'At least 8 characters.']) ?>
    <?= bz_field('Confirm password', bz_input('confirm_password', ['id' => 'confirm_password', 'type' => 'password', 'required' => true, 'minlength' => 8, 'autocomplete' => 'new-password']), ['for' => 'confirm_password']) ?>
  </div>
  <?= bz_button('Create account', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
</form>
<?php endif; ?>
