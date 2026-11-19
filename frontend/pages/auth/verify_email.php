<?php
$authHeading = 'Verification link invalid';
?>
<div class="flex items-start gap-3 text-warning-fg">
  <span class="mt-0.5 shrink-0"><?= ui_icon('alert', 'w-6 h-6', 2) ?></span>
  <p class="text-base text-ink">This verification link is invalid or has expired. Verification links are valid for 24 hours.</p>
</div>
<div class="mt-6 space-y-3">
  <?= bz_button('Register again', ['href' => BASE_URL . '/register.php', 'size' => 'lg', 'class' => 'w-full']) ?>
  <?= bz_button('Contact support', ['href' => 'mailto:support@bizlq.com', 'variant' => 'secondary', 'class' => 'w-full']) ?>
</div>
