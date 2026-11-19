<?php
// Edit one expense; recording a new one happens in a sheet on the list.
$fid = 'exp-edit';
?>
<?= bz_page('Edit expense', ['back' => [BASE_URL . '/expenses.php', 'Expenses']]) ?>
<form method="POST" enctype="multipart/form-data" class="max-w-2xl">
  <?= CSRF::field() ?>
  <input type="hidden" name="action" value="update">
  <input type="hidden" name="id" value="<?= (int)$editExp['id'] ?>">
  <?= bz_card_open() ?>
    <?php require __DIR__ . '/fields.php'; ?>
    <div class="mt-6 flex flex-col-reverse sm:flex-row sm:justify-end gap-3">
      <?= bz_button('Cancel', ['href' => BASE_URL . '/expenses.php', 'variant' => 'secondary']) ?>
      <?= bz_button('Update', ['type' => 'submit', 'size' => 'lg']) ?>
    </div>
  <?= bz_card_close() ?>
</form>
