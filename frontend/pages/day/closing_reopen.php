<?php
// A closed day: offer to reopen it.
?>
<?= bz_page('Closing stock', ['subtitle' => 'This day is closed.']) ?>
<?= bz_card_open(['class' => 'max-w-lg']) ?>
  <p class="text-base text-ink">The day for <strong><?= e(date('D, j M Y', strtotime($date))) ?></strong> is closed.</p>
  <form method="POST" class="mt-4" data-confirm="Reopen this day? This is recorded, and only allowed while no later day exists.">
    <?= CSRF::field() ?>
    <input type="hidden" name="action" value="reopen">
    <input type="hidden" name="record_date" value="<?= e($date) ?>">
    <?= bz_button('Reopen the day', ['type' => 'submit', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?>
  </form>
<?= bz_card_close() ?>
