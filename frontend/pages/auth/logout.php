<?php
$fromCrm     = $return !== '';
$authHeading = $fromCrm ? 'Sign out of both apps?' : 'Sign out?';
$authLead    = $fromCrm ? 'You are already signed out of the Customers app.' : 'You will need your password to sign in again.';
?>
<form method="POST" action="<?= BASE_URL ?>/logout.php" class="space-y-3">
  <?= CSRF::field() ?>
  <?php if ($fromCrm): ?>
  <input type="hidden" name="return" value="<?= e($return) ?>">
  <p class="text-base text-ink-2">If you leave now you stay signed in here, and the Customers app will sign you straight back in.</p>
  <?php endif; ?>
  <?= bz_button('Sign out', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full']) ?>
  <?= bz_button('Stay signed in', ['href' => BASE_URL . '/index.php', 'variant' => 'quiet', 'class' => 'w-full']) ?>
</form>
