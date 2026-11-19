<?php
// Not eligible yet: say why and offer the way back.
?>
<?= bz_page('Enterprise', ['back' => [BASE_URL . '/index.php', 'Back to dashboard']]) ?>
<?= bz_card_open(['class' => 'max-w-lg']) ?>
  <p class="text-base font-semibold text-ink">Enterprise upgrade isn't available yet</p>
  <p class="mt-1 text-base text-ink-2">Your account isn't enabled for the Enterprise upgrade. Contact your administrator to unlock it<?= !Plan::hasAccess() ? ', and ensure your subscription is active' : '' ?>.</p>
<?= bz_card_close() ?>
