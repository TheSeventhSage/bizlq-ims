<?php
// A tenant id that does not exist.
?>
<?= bz_page('Not found') ?>
<?= bz_card_open(['pad' => false, 'class' => 'max-w-lg']) ?>
  <?= bz_empty('That tenant doesn\'t exist.', bz_button('Back to tenants', ['href' => BASE_URL . '/superadmin/index.php', 'variant' => 'secondary'])) ?>
<?= bz_card_close() ?>
