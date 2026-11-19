<?php
// Branded 404 for a missing or foreign record; caller sends the 404 status.
$pageTitle = 'Not found';
ob_start(); ?>
<?= bz_page('Not found') ?>
<?= bz_card_open(['class' => 'max-w-lg']) ?>
  <p class="text-base font-semibold text-ink">We can't find that record.</p>
  <p class="mt-1 text-base text-ink-3">It may have been removed, or it belongs to a different account.</p>
  <div class="mt-6"><?= bz_button('Back to dashboard', ['href' => BASE_URL . '/index.php', 'size' => 'lg', 'class' => 'w-full sm:w-auto']) ?></div>
<?= bz_card_close() ?>
<?php
$content = ob_get_clean();
renderView('', ['pageTitle' => $pageTitle, 'content' => $content]);
