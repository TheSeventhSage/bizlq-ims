<?php
// Confirming a Paystack payment; pay_poll.js swaps the state.
$poll = BASE_URL . '/payments/callback.php?ajax=1&reference=' . rawurlencode($reference);
$states = [
    'pending' => ['Confirming your payment…', 'Checking with the payment gateway. This takes a moment.'],
    'failed'  => ['Payment not completed', 'You can try again. You will not be charged twice.'],
    'error'   => ['Could not confirm yet', 'If you paid, your plan will start shortly. Check again in a minute.'],
];
?>
<div class="max-w-md mx-auto py-16 text-center" data-pay-poll="<?= e($poll) ?>" data-home="<?= BASE_URL ?>/index.php" data-state="<?= e($state) ?>">
  <?php foreach ($states as $key => [$head, $line]): ?>
  <section data-for="<?= $key ?>" class="space-y-3<?= $key === $state ? '' : ' hidden' ?>">
    <?php if ($key === 'pending'): ?>
    <div class="w-12 h-12 mx-auto rounded-full border-4 border-line border-t-primary animate-spin" aria-hidden="true"></div>
    <?php else: ?>
    <span class="inline-flex <?= $key === 'failed' ? 'text-danger-fg' : 'text-warning-fg' ?>"><?= ui_icon($key === 'failed' ? 'x' : 'alert', 'w-10 h-10', 2) ?></span>
    <?php endif; ?>
    <h1 class="text-xl font-bold text-ink" <?= $key === $state ? 'role="status"' : '' ?>><?= e($head) ?></h1>
    <p class="text-base text-ink-2"><?= e($line) ?></p>
    <?php if ($key !== 'pending'): ?>
    <div class="pt-3 space-y-3">
      <?= $key === 'failed'
          ? bz_button('Try again', ['href' => BASE_URL . '/upgrade.php', 'size' => 'lg', 'class' => 'w-full'])
          : bz_button('Check again', ['type' => 'button', 'size' => 'lg', 'class' => 'w-full', 'attrs' => 'data-pay-retry']) ?>
      <?= bz_button('Back to dashboard', ['href' => BASE_URL . '/index.php', 'variant' => 'quiet', 'class' => 'w-full']) ?>
    </div>
    <?php endif; ?>
  </section>
  <?php endforeach; ?>
</div>
<script src="<?= BASE_URL ?>/assets/js/pay_poll.js?v=<?= (int)@filemtime(PUBLIC_PATH . '/assets/js/pay_poll.js') ?>" defer></script>
